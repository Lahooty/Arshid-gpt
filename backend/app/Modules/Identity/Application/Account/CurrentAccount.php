<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Account;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Installation\InstallationContext;

final class CurrentAccount
{
    /**
     * Resolve the one installation directly from its persisted Owner.
     *
     * The installation database is the site boundary. No account or membership
     * record participates in resolving the active installation.
     */
    public function forUser(int $userId): ?InstallationContext
    {
        if (DB::table('users')->where('id', $userId)->where('status', 'active')->doesntExist()) {
            return null;
        }

        $owner = DB::table('identity_site_owner')
            ->where('site_key', 'primary')
            ->first(['user_id']);

        if ($owner === null) {
            return null;
        }

        return new InstallationContext((int) $owner->user_id);
    }
}
