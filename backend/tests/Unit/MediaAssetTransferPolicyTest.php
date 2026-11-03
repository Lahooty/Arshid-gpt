<?php

declare(strict_types=1);

namespace Tests\\Unit;

use DomainException;
use Modules\\Asset\\Application\\Services\\MediaAssetTransferPolicy;
use PHPUnit\\Framework\\TestCase;

final class MediaAssetTransferPolicyTest extends TestCase
{
    public function test_unused_asset_can_be_moved(): void
    {
        $policy = new MediaAssetTransferPolicy();

        self::assertSame('move', $policy->operationForUsageCount(0));
        $policy->assertMoveAllowed(0);
    }

    public function test_asset_with_one_or_more_usages_can_only_be_copied(): void
    {
        $policy = new MediaAssetTransferPolicy();

        self::assertSame('copy', $policy->operationForUsageCount(1));
        self::assertSame('copy', $policy->operationForUsageCount(3));

        $this->expectException(DomainException::class);
        $policy->assertMoveAllowed(1);
    }

    public function test_negative_usage_count_is_rejected(): void
    {
        $policy = new MediaAssetTransferPolicy();

        $this->expectException(DomainException::class);
        $policy->operationForUsageCount(-1);
    }
}
