<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\Asset\Application\Services\ResolveUserAvatar;

final class UpdateUserProfile
{
    public function execute(User $user, string $name, ?int $avatarAssetId, bool $avatarWasProvided, string $tenantId, ResolveUserAvatar $avatars): User
    {
        $name = trim($name);

        if ($name === '') {
            throw new \InvalidArgumentException('User name is required.');
        }

        return DB::transaction(function () use ($user, $name, $avatarAssetId, $avatarWasProvided, $tenantId, $avatars): User {
            $userId = (int) $user->getAuthIdentifier();
            $lockedUser = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if ($lockedUser === null) {
                throw new ModelNotFoundException;
            }

            if ($avatarWasProvided && $avatarAssetId !== null) {
                $avatars->assertUsable($avatarAssetId, $tenantId, $userId, true);
            }

            $attributes = ['name' => $name];
            if ($avatarWasProvided) {
                $attributes['avatar_asset_id'] = $avatarAssetId;
            }
            $user->forceFill($attributes)->save();

            return $user->refresh();
        });
    }
}
