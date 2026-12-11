<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Measurement\MeasurementUnitProfileRepository;
use Modules\Settings\Domain\Measurement\MeasurementSystem;
use Modules\Settings\Domain\Measurement\MeasurementUnit;
use Modules\Settings\Domain\Measurement\MeasurementUnitProfile;
use Modules\Settings\Infrastructure\Persistence\Models\TenantMeasurementUnitProfile;

final class EloquentMeasurementUnitProfileRepository implements MeasurementUnitProfileRepository
{
    public function save(string $installationContext, MeasurementUnitProfile $profile): void
    {
        TenantMeasurementUnitProfile::query()->updateOrCreate(
            ['id' => 1],
            [
                'country_code' => $profile->countryCode,
                'measurement_system' => $profile->system->value,
                'enabled_units' => $profile->unitValues(),
            ],
        );
    }

    public function get(string $installationContext): ?MeasurementUnitProfile
    {
        $record = TenantMeasurementUnitProfile::query()->find(1);

        if ($record === null) {
            return null;
        }

        /** @var mixed $enabledUnits */
        $enabledUnits = $record->enabled_units;

        if (! is_array($enabledUnits)) {
            throw new \UnexpectedValueException('Stored measurement units must be an array.');
        }

        return new MeasurementUnitProfile(
            $record->country_code,
            MeasurementSystem::from($record->measurement_system),
            array_values(array_map(
                static fn (mixed $value): MeasurementUnit => MeasurementUnit::from((string) $value),
                $enabledUnits,
            )),
        );
    }
}
