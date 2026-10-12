<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Application\Media\MediaAltTextResolver;
use PHPUnit\Framework\TestCase;

final class MediaAltTextResolverTest extends TestCase
{
    public function test_manual_alt_override_has_priority(): void
    {
        self::assertSame('Manual description', (new MediaAltTextResolver())->resolve(' Manual description ', 'Page H1', 'photo_01.webp'));
    }

    public function test_page_h1_is_used_when_override_is_empty(): void
    {
        self::assertSame('Page H1', (new MediaAltTextResolver())->resolve(' ', 'Page H1', 'photo_01.webp'));
    }

    public function test_filename_is_not_used_as_alt_fallback(): void
    {
        self::assertSame('', (new MediaAltTextResolver())->resolve(null, null, 'team-photo.webp'));
    }
}
