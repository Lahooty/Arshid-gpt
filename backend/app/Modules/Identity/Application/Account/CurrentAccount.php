<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Account;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Infrastructure\Persistence\Models\Account;

final class CurrentAccount
{
    public function forUser(int $userId): ?Account
    {
        $tenantId = DB::table('identity_memberships')
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->orderBy('id')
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
