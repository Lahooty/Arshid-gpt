<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Media\MediaAltTextResolver;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Domain\Media\WatermarkLevel;
use PHPUnit\Framework\TestCase;

final class MediaAltTextResolverTest extends TestCase
{
    public function test_manual_alt_override_has_priority(): void
    {
        self::assertSame('Manual description', (new MediaAltTextResolver())->resolve(' Manual description ', 'Page H1', 'photo_01.webp'));
    }

    public function test_page_h1_is_used_when_override_is_blank(): void
    {
        self::assertSame('Page H1', (new MediaAltTextResolver())->resolve('   ', 'Page H1', 'photo_01.webp'));
    }

    public function test_filename_is_last_resort_when_no_contextual_title_exists(): void
    {
        self::assertSame('team photo', (new MediaAltTextResolver())->resolve(null, null, 'team-photo.webp'));
    }

    public function test_user_library_is_personally_owned_and_separate_from_site_library(): void
    {
        self::assertTrue(LibraryType::USER->requiresOwner());
        self::assertFalse(LibraryType::SITE->requiresOwner());
        self::assertNotSame(LibraryType::USER->storageDisk(), LibraryType::SITE->storageDisk());
    }

    public function test_all_watermark_levels_have_distinct_policy_defaults(): void
    {
        self::assertSame(4, count(WatermarkLevel::cases()));
        self::assertSame('random', WatermarkLevel::RANDOM->defaults()['position_strategy']);
        self::assertSame('tiled', WatermarkLevel::HARD->defaults()['position_strategy']);
        self::assertLessThan(WatermarkLevel::LIGHT->defaults()['opacity'], WatermarkLevel::SUPER_LIGHT->defaults()['opacity']);
    }
}
