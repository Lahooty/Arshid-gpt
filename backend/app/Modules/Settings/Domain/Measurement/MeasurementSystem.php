<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Measurement;

enum MeasurementSystem: string
{
    case METRIC = 'metric';
    case IMPERIAL = 'imperial';
    case CUSTOM = 'custom';
}
