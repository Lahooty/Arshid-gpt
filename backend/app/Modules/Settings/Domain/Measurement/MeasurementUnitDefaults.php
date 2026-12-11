<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Measurement;

final class MeasurementUnitDefaults
{
    /** @return list<MeasurementUnit> */
    public static function forCountry(string $countryCode): array
    {
        return self::forSystem(self::systemForCountry($countryCode));
    }

    public static function systemForCountry(string $countryCode): MeasurementSystem
    {
        return match (strtoupper($countryCode)) {
            'US', 'LR', 'MM' => MeasurementSystem::IMPERIAL,
            default => MeasurementSystem::METRIC,
        };
    }

    /** @return list<MeasurementUnit> */
    public static function forSystem(MeasurementSystem $system): array
    {
        return match ($system) {
            MeasurementSystem::IMPERIAL => [
                MeasurementUnit::PIECE, MeasurementUnit::POUND, MeasurementUnit::FOOT,
                MeasurementUnit::SQUARE_FOOT, MeasurementUnit::CUBIC_FOOT, MeasurementUnit::GALLON,
            ],
            MeasurementSystem::METRIC => [
                MeasurementUnit::PIECE, MeasurementUnit::KILOGRAM, MeasurementUnit::METER,
                MeasurementUnit::SQUARE_METER, MeasurementUnit::CUBIC_METER, MeasurementUnit::LITER,
            ],
            MeasurementSystem::CUSTOM => [MeasurementUnit::PIECE],
        };
    }

    public static function profileForCountry(string $countryCode): MeasurementUnitProfile
    {
        return new MeasurementUnitProfile(
            strtoupper($countryCode),
            self::systemForCountry($countryCode),
            self::forCountry($countryCode),
        );
    }
}
