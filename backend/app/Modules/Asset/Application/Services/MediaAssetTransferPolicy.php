<?php

declare(strict_types=1);

namespace Modules\\Asset\\Application\\Services;

use DomainException;

final class MediaAssetTransferPolicy
{
    public function assertMoveAllowed(int $usageCount): void
    {
        if ($usageCount < 0) {
            throw new DomainException('Media usage count cannot be negative.');
        }

        if ($usageCount > 0) {
            throw new DomainException('A media asset with active site references can only be copied.');
        }
    }

    public function operationForUsageCount(int $usageCount): string
    {
        if ($usageCount < 0) {
            throw new DomainException('Media usage count cannot be negative.');
        }

        return $usageCount === 0 ? 'move' : 'copy';
    }
}
