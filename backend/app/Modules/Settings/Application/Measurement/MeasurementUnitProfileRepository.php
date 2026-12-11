<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Measurement;

use Modules\Settings\Domain\Measurement\MeasurementUnitProfile;

interface MeasurementUnitProfileRepository
{
    public function save(string $installationContext, MeasurementUnitProfile $profile): void;

    public function get(string $installationContext): ?MeasurementUnitProfile;
}
