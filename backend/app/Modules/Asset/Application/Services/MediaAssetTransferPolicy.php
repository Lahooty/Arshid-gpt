<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Modules\Asset\Domain\Media\MediaAssetTransferPolicy as DomainMediaAssetTransferPolicy;

final class MediaAssetTransferPolicy
{
    private DomainMediaAssetTransferPolicy $policy;

    public function __construct()
    {
        $this->policy = new DomainMediaAssetTransferPolicy;
    }

    public function assertMoveAllowed(int $usageCount): void
    {
        $this->policy->assertMoveAllowed($usageCount);
    }

    public function operationForUsageCount(int $usageCount): string
    {
        return $this->policy->operationForUsageCount($usageCount);
    }
}
