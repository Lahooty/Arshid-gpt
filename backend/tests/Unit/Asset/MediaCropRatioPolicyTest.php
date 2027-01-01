<?php

declare(strict_types=1);

namespace Tests\Unit\Asset;

use Modules\Asset\Domain\Media\MediaCropRatioPolicy;
use PHPUnit\Framework\TestCase;

final class MediaCropRatioPolicyTest extends TestCase
{
    public function test_free_and_fixed_crop_modes_are_supported(): void
    {
        self::assertTrue(MediaCropRatioPolicy::allowsCropDimensions([
            'enabled' => true, 'mode' => 'free',
        ], 1600, 900));

        self::assertTrue(MediaCropRatioPolicy::allowsCropDimensions([
            'enabled' => true, 'mode' => 'fixed', 'aspect_ratio' => '16:9',
        ], 1600, 900));

        self::assertFalse(MediaCropRatioPolicy::allowsCropDimensions([
            'enabled' => true, 'mode' => 'fixed', 'aspect_ratio' => '1:1',
        ], 1600, 900));
    }

    public function test_unknown_or_malformed_crop_modes_fail_closed(): void
    {
        foreach (['unknown', '', null, 17] as $mode) {
            self::assertFalse(MediaCropRatioPolicy::allowsCropDimensions([
                'enabled' => true, 'mode' => $mode,
            ], 1600, 900));
        }
    }

    public function test_disabled_or_invalid_dimensions_never_allow_crop(): void
    {
        self::assertFalse(MediaCropRatioPolicy::allowsCropDimensions([
            'enabled' => false, 'mode' => 'free',
        ], 1600, 900));

        self::assertFalse(MediaCropRatioPolicy::allowsCropDimensions([
            'enabled' => true, 'mode' => 'free',
        ], 0, 900));

        self::assertFalse(MediaCropRatioPolicy::allowsCropDimensions([
            'enabled' => true, 'mode' => 'free',
        ], 1600, 0));
    }

    public function test_unknown_mode_also_blocks_editor_selection(): void
    {
        self::assertFalse(MediaCropRatioPolicy::allowsEditorSelection([
            'enabled' => true, 'mode' => 'unexpected', 'aspect_ratio' => 'original',
        ], 'original', 1600, 900));
    }
}
