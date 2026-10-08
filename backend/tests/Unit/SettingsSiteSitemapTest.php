<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Modules\Settings\Domain\Site\SiteSitemap;
use PHPUnit\Framework\TestCase;

final class SettingsSiteSitemapTest extends TestCase
{
    public function test_sitemap_round_trips_to_array(): void
    {
        $sitemap = new SiteSitemap(maxUrlsPerFile: 1000, changeFrequency: 'daily');

        self::assertSame(1000, $sitemap->toArray()['max_urls_per_file']);
        self::assertSame('daily', $sitemap->toArray()['change_frequency']);
    }

    public function test_sitemap_rejects_invalid_url_limit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SiteSitemap(maxUrlsPerFile: 50001);
    }
}
