<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Modules\Settings\Domain\Geography\GeographicEntityType;
use Modules\Settings\Domain\Geography\SiteDependentTerritory;
use Modules\Settings\Domain\Geography\SiteRegion;
use Modules\Settings\Domain\Site\SiteCountryCode;
use PHPUnit\Framework\TestCase;

final class SettingsGeographyTest extends TestCase
{
    public function test_geographic_entity_types_are_distinct(): void
    {
        self::assertSame('country', GeographicEntityType::COUNTRY->value);
        self::assertSame('region', GeographicEntityType::REGION->value);
        self::assertSame('dependent_territory', GeographicEntityType::DEPENDENT_TERRITORY->value);
    }

    public function test_region_belongs_to_a_country_and_can_have_a_parent_region(): void
    {
        $region = new SiteRegion('CA', 'California', SiteCountryCode::US);

        self::assertSame('CA', $region->code);
        self::assertSame('California', $region->name);
        self::assertSame(SiteCountryCode::US, $region->countryCode);
        self::assertNull($region->parentCode);
    }

    public function test_dependent_territory_belongs_to_an_administering_country(): void
    {
        $territory = new SiteDependentTerritory('PR', 'Puerto Rico', SiteCountryCode::US);

        self::assertSame('PR', $territory->code);
        self::assertSame('Puerto Rico', $territory->name);
        self::assertSame(SiteCountryCode::US, $territory->administeringCountryCode);
    }

    public function test_empty_region_values_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SiteRegion('', 'California', SiteCountryCode::US);
    }

    public function test_empty_territory_values_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SiteDependentTerritory('PR', '', SiteCountryCode::US);
    }
}
