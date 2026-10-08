<?php

declare(strict_types=1);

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

it('uses metric defaults for Iran', function (): void {
    $profile = MeasurementUnitDefaults::profileForCountry('IR');

    expect($profile->has(MeasurementUnit::KILOGRAM))->toBeTrue()
        ->and($profile->has(MeasurementUnit::METER))->toBeTrue()
        ->and($profile->has(MeasurementUnit::SQUARE_METER))->toBeTrue()
        ->and($profile->has(MeasurementUnit::CUBIC_METER))->toBeTrue();
});

it('allows tenant-specific unit overrides', function (): void {
    $profile = MeasurementUnitDefaults::profileForCountry('IR')
        ->enable(MeasurementUnit::GRAM)
        ->disable(MeasurementUnit::LITER);

    expect($profile->has(MeasurementUnit::GRAM))->toBeTrue()
        ->and($profile->has(MeasurementUnit::LITER))->toBeFalse();
});

it('converts units within the same dimension', function (): void {
    expect(MeasurementUnit::KILOGRAM->convertTo(MeasurementUnit::GRAM, 2))
        ->toBe(2000.0);
});

it('rejects conversions across dimensions', function (): void {
    MeasurementUnit::KILOGRAM->convertTo(MeasurementUnit::METER, 1);
})->throws(InvalidArgumentException::class);

it('preserves the profile country code', function (): void {
    $profile = new MeasurementUnitProfile('IR', MeasurementSystem::METRIC, [MeasurementUnit::PIECE]);

    expect($profile->countryCode)->toBe('IR');
});

it('uses country only to recommend a measurement system', function (): void {
    expect(MeasurementUnitDefaults::systemForCountry('US'))->toBe(MeasurementSystem::IMPERIAL)
        ->and(MeasurementUnitDefaults::systemForCountry('IR'))->toBe(MeasurementSystem::METRIC);
});

it('switches to custom when the tenant manually changes units', function (): void {
    $profile = MeasurementUnitDefaults::profileForCountry('US')->enable(MeasurementUnit::METER);

    expect($profile->system)->toBe(MeasurementSystem::CUSTOM)
        ->and($profile->has(MeasurementUnit::METER))->toBeTrue();
});

it('sets site country and only initializes measurement defaults when absent', function (): void {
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

    expect($countries->country?->countryCode)->toBe('US')
        ->and($measurements->profile?->system)->toBe(MeasurementSystem::IMPERIAL);

    $measurements->profile = MeasurementUnitDefaults::profileForCountry('US')
        ->enable(MeasurementUnit::METER);

    $service->execute('tenant-1', 'IR');

    expect($countries->country?->countryCode)->toBe('IR')
        ->and($measurements->profile?->has(MeasurementUnit::METER))->toBeTrue()
        ->and($measurements->profile?->system)->toBe(MeasurementSystem::CUSTOM);
});
