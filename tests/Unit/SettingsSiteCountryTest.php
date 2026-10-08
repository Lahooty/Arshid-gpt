<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Modules\Settings\Domain\Site\SiteCountry;
use Modules\Settings\Domain\Site\SiteCountryCode;
use PHPUnit\Framework\TestCase;

final class SettingsSiteCountryTest extends TestCase
{
    public function test_supports_exactly_195_countries(): void
    {
        self::assertCount(195, SiteCountryCode::cases());
    }

    public function test_accepts_all_supported_country_codes(): void
    {
        foreach (SiteCountryCode::cases() as $country) {
            self::assertSame($country->value, new SiteCountry($country->value)->countryCode);
        }
    }

    public function test_normalizes_lowercase_country_code(): void
    {
        self::assertSame('IR', new SiteCountry('ir')->countryCode);
    }

    public function test_rejects_unsupported_country_code(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SiteCountry('XX');
    }
}
