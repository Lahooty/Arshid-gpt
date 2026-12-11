<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Validation\ValidationException;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;

final class ResolveUserAvatar
{
    public function assertUsable(int $assetId, string $tenantId, int $ownerUserId, bool $lockForUpdate = false): UserMediaAsset
    {
        $query = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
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

        return $asset;
    }

    public function assertSelectableForTarget(
        int $assetId,
        string $tenantId,
        int $actorUserId,
        int $targetUserId,
        bool $lockForUpdate = false,
    ): UserMediaAsset {
        $query = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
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

        return $asset;
    }

    public function assertReferenced(int $assetId, string $tenantId): UserMediaAsset
    {
        $asset = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
            ->where('mime_type', 'like', 'image/%')
            ->where('processing_status', 'ready')
            ->find($assetId);

        abort_if($asset === null, 404, 'Avatar asset not found.');

        return $asset;
    }

    /** @return array<string, mixed>|null */
    public function payload(?int $assetId, string $tenantId, int $ownerUserId): ?array
    {
        if ($assetId === null) {
            return null;
        }

        $asset = UserMediaAsset::query()
            ->where('tenant_id', $tenantId)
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
