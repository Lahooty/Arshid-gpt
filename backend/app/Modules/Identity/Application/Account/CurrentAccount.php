<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Account;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Infrastructure\Persistence\Models\Account;

final class CurrentAccount
{
    /**
     * Resolve the account associated with this user's active membership.
     * Arshida configures one website per account/deployment; there is no
     * product-level site selector or multi-site membership workflow.
     */
    public function forUser(int $userId): ?Account
    {
        $tenantId = DB::table('identity_memberships')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->value('tenant_id');

        if (! is_string($tenantId)) {
            return null;
        }

        return Account::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->first();
    }
}
