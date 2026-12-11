<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Modules\Settings\Domain\Site\SiteSeo;
use PHPUnit\Framework\TestCase;

final class SettingsSiteSeoTest extends TestCase
{
    public function test_seo_round_trips_to_array(): void
    {
        $seo = new SiteSeo(
            defaultTitle: 'Arshida',
            titleTemplate: '%s | Arshida',
            twitterCard: 'summary',
        );

        self::assertSame('%s | Arshida', $seo->toArray()['title_template']);
        self::assertSame('summary', $seo->toArray()['twitter_card']);
    }

    public function test_seo_rejects_invalid_twitter_card(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SiteSeo('Arshida', twitterCard: 'invalid');
    }
}
