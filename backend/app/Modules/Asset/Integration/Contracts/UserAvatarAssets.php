<?php

declare(strict_types=1);

namespace Modules\Asset\Integration\Contracts;

interface UserAvatarAssets
{
    public function assertUsable(int $assetId, int $ownerUserId, bool $lockForUpdate = false): void;

    /** @return array{id: int, owner_user_id: int} */
    public function assertSelectableForTarget(
        int $assetId,
        int $actorUserId,
        int $targetUserId,
        bool $lockForUpdate = false,
    ): array;

    /** @return array<string, mixed>|null */
    public function payload(?int $assetId, int $ownerUserId): ?array;
}
