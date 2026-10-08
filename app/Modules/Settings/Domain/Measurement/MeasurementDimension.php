<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Measurement;

enum MeasurementDimension: string
{
    case COUNT = 'count';
    case MASS = 'mass';
    case LENGTH = 'length';
    case AREA = 'area';
    case VOLUME = 'volume';
}
