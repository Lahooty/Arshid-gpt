<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Contracts;

use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UserMediaAssetReference
{
    public function findOwnedImage(string $tenantId, int $userId, int $assetId): UserMediaAsset
    {
        $asset = UserMediaAsset::query()->forOwner($tenantId, $userId)->whereKey($assetId)->where('mime_type', 'like', 'image/%')->first();
        if ($asset === null) {
            throw new NotFoundHttpException('Profile media must be an image owned by the authenticated user.');
        }

        return $asset;
    }
}
