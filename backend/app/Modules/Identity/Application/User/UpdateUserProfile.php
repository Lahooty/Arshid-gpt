<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Modules\Asset\Application\Services\ResolveUserAvatar;

final class UpdateUserProfile
{
    public function execute(User $user, string $name, ?int $avatarAssetId, bool $avatarWasProvided, string $tenantId, ResolveUserAvatar $avatars): User
    {
        $name = trim($name);

        if ($name === '') {
            throw new \InvalidArgumentException('User name is required.');
        }

        if ($avatarWasProvided && $avatarAssetId !== null) {
            $avatars->assertUsable($avatarAssetId, $tenantId, (int) $user->getAuthIdentifier());
        }

        $attributes = ['name' => $name];
        if ($avatarWasProvided) {
            $attributes['avatar_asset_id'] = $avatarAssetId;
        }
        $user->forceFill($attributes)->save();

        return $user->refresh();
    }
}
