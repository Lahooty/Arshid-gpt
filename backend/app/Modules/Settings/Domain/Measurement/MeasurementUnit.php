<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Measurement;

use InvalidArgumentException;

enum MeasurementUnit: string
{
    case PIECE = 'piece';
    case GRAM = 'g';
    case KILOGRAM = 'kg';
    case TONNE = 't';
    case MILLIMETER = 'mm';
    case CENTIMETER = 'cm';
    case METER = 'm';
    case KILOMETER = 'km';
    case SQUARE_METER = 'm2';
    case CUBIC_METER = 'm3';
    case LITER = 'l';

    public function dimension(): MeasurementDimension
    {
        return match ($this) {
            self::PIECE => MeasurementDimension::COUNT,
            self::GRAM, self::KILOGRAM, self::TONNE => MeasurementDimension::MASS,
            self::MILLIMETER, self::CENTIMETER, self::METER, self::KILOMETER => MeasurementDimension::LENGTH,
            self::SQUARE_METER => MeasurementDimension::AREA,
            self::CUBIC_METER, self::LITER => MeasurementDimension::VOLUME,
        };
    }

    public function factorToBase(): float
    {
        return match ($this) {
            self::PIECE => 1.0,
            self::GRAM => 1.0,
            self::KILOGRAM => 1000.0,
            self::TONNE => 1_000_000.0,
            self::MILLIMETER => 0.001,
            self::CENTIMETER => 0.01,
            self::METER => 1.0,
            self::KILOMETER => 1000.0,
            self::SQUARE_METER => 1.0,
            self::CUBIC_METER => 1.0,
            self::LITER => 0.001,
        };
    }

    public function convertTo(self $target, float $value): float
    {
        if ($this->dimension() !== $target->dimension()) {
            throw new InvalidArgumentException('Measurement units must belong to the same dimension.');
        }

        return $value * $this->factorToBase() / $target->factorToBase();
    }
}
