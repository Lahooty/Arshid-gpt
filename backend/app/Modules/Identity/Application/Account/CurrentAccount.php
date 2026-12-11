<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Account;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Infrastructure\Persistence\Models\Account;

final class CurrentAccount
{
    /**
     * Resolve the single account associated with this user's identity.
     *
     * Arshida has one website per account/deployment. A user has one identity
     * and belongs to exactly one account; ambiguous membership must fail closed.
     */
    public function forUser(int $userId): ?Account
    {
        if (DB::table('users')->where('id', $userId)->value('status') !== 'active') {
            return null;
        }

        $memberships = DB::table('identity_memberships')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->limit(2)
            ->get(['tenant_id']);

        if ($memberships->count() !== 1) {
            return null;
        }

        $tenantId = $memberships->first()->tenant_id;

        if (! is_string($tenantId)) {
            return null;
        }

        return Account::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first();
    }
}
