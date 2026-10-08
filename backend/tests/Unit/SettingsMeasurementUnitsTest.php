<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Modules\Settings\Application\Measurement\ConfigureMeasurementUnits;
use Modules\Settings\Application\Measurement\MeasurementUnitProfileRepository;
use Modules\Settings\Application\Site\SetSiteCountry;
use Modules\Settings\Application\Site\SiteCountryRepository;
use Modules\Settings\Domain\Measurement\MeasurementSystem;
use Modules\Settings\Domain\Measurement\MeasurementUnit;
use Modules\Settings\Domain\Measurement\MeasurementUnitDefaults;
use Modules\Settings\Domain\Measurement\MeasurementUnitProfile;
use Modules\Settings\Domain\Site\SiteCountry;
use PHPUnit\Framework\TestCase;

final class SettingsMeasurementUnitsTest extends TestCase
{
    public function test_uses_metric_defaults_for_iran(): void
    {
        $profile = MeasurementUnitDefaults::profileForCountry('IR');

        $this->assertTrue($profile->has(MeasurementUnit::KILOGRAM));
        $this->assertTrue($profile->has(MeasurementUnit::METER));
        $this->assertTrue($profile->has(MeasurementUnit::SQUARE_METER));
        $this->assertTrue($profile->has(MeasurementUnit::CUBIC_METER));
    }

    public function test_allows_tenant_specific_unit_overrides(): void
    {
        $profile = MeasurementUnitDefaults::profileForCountry('IR')
            ->enable(MeasurementUnit::GRAM)
            ->disable(MeasurementUnit::LITER);

        $this->assertTrue($profile->has(MeasurementUnit::GRAM));
        $this->assertFalse($profile->has(MeasurementUnit::LITER));
    }

    public function test_converts_units_within_the_same_dimension(): void
    {
        $this->assertSame(2000.0, MeasurementUnit::KILOGRAM->convertTo(MeasurementUnit::GRAM, 2));
    }

    public function test_rejects_conversions_across_dimensions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MeasurementUnit::KILOGRAM->convertTo(MeasurementUnit::METER, 1);
    }

    public function test_preserves_the_profile_country_code(): void
    {
        $profile = new MeasurementUnitProfile('IR', MeasurementSystem::METRIC, [MeasurementUnit::PIECE]);

        $this->assertSame('IR', $profile->countryCode);
    }

    public function test_uses_country_only_to_recommend_a_measurement_system(): void
    {
        $this->assertSame(MeasurementSystem::IMPERIAL, MeasurementUnitDefaults::systemForCountry('US'));
        $this->assertSame(MeasurementSystem::METRIC, MeasurementUnitDefaults::systemForCountry('IR'));
    }

    public function test_switches_to_custom_when_the_tenant_manually_changes_units(): void
    {
        $profile = MeasurementUnitDefaults::profileForCountry('US')->enable(MeasurementUnit::METER);

        $this->assertSame(MeasurementSystem::CUSTOM, $profile->system);
        $this->assertTrue($profile->has(MeasurementUnit::METER));
    }

    public function test_sets_site_country_and_only_initializes_measurement_defaults_when_absent(): void
    {
        $countries = new class implements SiteCountryRepository
            {
            public ?SiteCountry $country = null;

            public function save(string $tenantId, SiteCountry $country): void
            {
                $this->country = $country;
            }

            public function get(string $tenantId): ?SiteCountry
            {
                return $this->country;
            }
        };

        $measurements = new class implements MeasurementUnitProfileRepository
            {
            public ?MeasurementUnitProfile $profile = null;

            public function save(string $tenantId, MeasurementUnitProfile $profile): void
            {
                $this->profile = $profile;
            }

            public function get(string $tenantId): ?MeasurementUnitProfile
            {
                return $this->profile;
            }
        };

        $service = new SetSiteCountry($countries, new ConfigureMeasurementUnits($measurements));

        $service->execute('tenant-1', 'US');

        $this->assertSame('US', $countries->country?->countryCode);
        $this->assertSame(MeasurementSystem::IMPERIAL, $measurements->profile?->system);

        $measurements->profile = MeasurementUnitDefaults::profileForCountry('US')
            ->enable(MeasurementUnit::METER);

        $service->execute('tenant-1', 'IR');

        $this->assertSame('IR', $countries->country?->countryCode);
        $this->assertTrue($measurements->profile?->has(MeasurementUnit::METER));
        $this->assertSame(MeasurementSystem::CUSTOM, $measurements->profile?->system);
    }
}
