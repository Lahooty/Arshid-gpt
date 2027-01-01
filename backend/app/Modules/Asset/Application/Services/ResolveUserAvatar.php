<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Validation\ValidationException;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Integration\Contracts\UserAvatarAssets;

final class ResolveUserAvatar implements UserAvatarAssets
{
    public function assertUsable(int $assetId, int $ownerUserId, bool $lockForUpdate = false): void
    {
        $query = UserMediaAsset::query()
            ->where('owner_user_id', $ownerUserId)
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready');
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $asset = $query->find($assetId);

        if ($asset === null) {
            throw ValidationException::withMessages(['avatar_asset_id' => 'آواتار باید یک تصویر آماده و متعلق به کتابخانه رسانه شخصی همین کاربر باشد.']);
        }
    }

    public function assertSelectableForTarget(
        int $assetId,
        int $actorUserId,
        int $targetUserId,
        bool $lockForUpdate = false,
    ): array {
        $query = UserMediaAsset::query()
            ->whereIn('owner_user_id', array_values(array_unique([$actorUserId, $targetUserId])))
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready');
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }
        $asset = $query->find($assetId);

        if ($asset === null) {
            throw ValidationException::withMessages(['avatar_asset_id' => 'آواتار باید تصویر آماده‌ای از گالری شخصی مدیر یا کاربر مقصد باشد.']);
        }

        return [
            'id' => (int) $asset->getKey(),
            'owner_user_id' => (int) $asset->owner_user_id,
        ];
    }

    public function assertReferenced(int $assetId): UserMediaAsset
    {
        $asset = UserMediaAsset::query()
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready')
            ->find($assetId);

        abort_if($asset === null, 404, 'Avatar asset not found.');

        return $asset;
    }

    /** @return array<string, mixed>|null */
    public function payload(?int $assetId, int $ownerUserId): ?array
    {
        if ($assetId === null) {
            return null;
        }

        $asset = UserMediaAsset::query()
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready')
            ->find($assetId);

        if ($asset === null) {
            return null;
        }

        return [
            'id' => (int) $asset->id,
            'mime_type' => $asset->mime_type,
            'width' => $asset->width,
            'height' => $asset->height,
            'url' => route('user.avatar.show'),
        ];
    }
}
