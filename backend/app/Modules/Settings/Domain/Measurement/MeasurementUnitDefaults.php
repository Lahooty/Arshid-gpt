<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Measurement;

final class MeasurementUnitDefaults
{
    /** @return list<MeasurementUnit> */
    public static function forCountry(string $countryCode): array
    {
        return match (strtoupper($countryCode)) {
            'IR' => [
                MeasurementUnit::PIECE,
                MeasurementUnit::KILOGRAM,
                MeasurementUnit::METER,
                MeasurementUnit::SQUARE_METER,
                MeasurementUnit::CUBIC_METER,
                MeasurementUnit::LITER,
            ],
            default => [
                MeasurementUnit::PIECE,
                MeasurementUnit::KILOGRAM,
                MeasurementUnit::METER,
                MeasurementUnit::SQUARE_METER,
                MeasurementUnit::CUBIC_METER,
                MeasurementUnit::LITER,
            ],
        };
    }

    public static function profileForCountry(string $countryCode): MeasurementUnitProfile
    {
        return new MeasurementUnitProfile(
            strtoupper($countryCode),
            self::forCountry($countryCode),
        );
    }
}
