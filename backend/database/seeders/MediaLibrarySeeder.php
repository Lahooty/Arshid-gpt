<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaFolder;
use Modules\Identity\Application\Account\CurrentAccount;

final class MediaLibrarySeeder extends Seeder
{
    public function run(): void
    {
        if (! filter_var(env('MEDIA_SEED_DEMO_DATA', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $accounts = app(CurrentAccount::class);
        User::query()->orderBy('id')->chunkById(100, function ($users) use ($accounts): void {
            foreach ($users as $user) {
                $account = $accounts->forUser((int) $user->getAuthIdentifier());
                if ($account === null) continue;
                $tenantId = (string) $account->tenant_id;

                SiteMediaFolder::query()->firstOrCreate(
                    ['tenant_id' => $tenantId, 'parent_id' => null, 'slug' => 'general'],
                    ['name' => 'General', 'sort_order' => 0],
                );
                UserMediaFolder::query()->firstOrCreate(
                    ['tenant_id' => $tenantId, 'owner_user_id' => (int) $user->getAuthIdentifier(), 'parent_id' => null, 'slug' => 'personal'],
                    ['name' => 'Personal', 'sort_order' => 0],
                );
            }
        });
    }
}
