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
    case OUNCE = 'oz';
    case POUND = 'lb';
    case INCH = 'in';
    case FOOT = 'ft';
    case YARD = 'yd';
    case MILE = 'mi';
    case SQUARE_FOOT = 'ft2';
    case CUBIC_FOOT = 'ft3';
    case GALLON = 'gal';

    public function dimension(): MeasurementDimension
    {
        return match ($this) {
            self::PIECE => MeasurementDimension::COUNT,
            self::GRAM, self::KILOGRAM, self::TONNE, self::OUNCE, self::POUND => MeasurementDimension::MASS,
            self::MILLIMETER, self::CENTIMETER, self::METER, self::KILOMETER, self::INCH, self::FOOT, self::YARD, self::MILE => MeasurementDimension::LENGTH,
            self::SQUARE_METER, self::SQUARE_FOOT => MeasurementDimension::AREA,
            self::CUBIC_METER, self::LITER, self::CUBIC_FOOT, self::GALLON => MeasurementDimension::VOLUME,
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
            self::OUNCE => 28.349523125,
            self::POUND => 453.59237,
            self::INCH => 0.0254,
            self::FOOT => 0.3048,
            self::YARD => 0.9144,
            self::MILE => 1609.344,
            self::SQUARE_FOOT => 0.09290304,
            self::CUBIC_FOOT => 0.028316846592,
            self::GALLON => 0.003785411784,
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
