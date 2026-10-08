<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Measurement;

use LogicException;
use Modules\Settings\Domain\Measurement\MeasurementUnit;
use Modules\Settings\Domain\Measurement\MeasurementUnitDefaults;
use Modules\Settings\Domain\Measurement\MeasurementUnitProfile;

final readonly class ConfigureMeasurementUnits
{
    public function __construct(
        private MeasurementUnitProfileRepository $repository,
    ) {
    }

    public function initializeForCountry(string $tenantId, string $countryCode): MeasurementUnitProfile
    {
        $profile = MeasurementUnitDefaults::profileForCountry($countryCode);
        $this->repository->save($tenantId, $profile);

        return $profile;
    }

    public function enable(string $tenantId, MeasurementUnit $unit): MeasurementUnitProfile
    {
        $profile = $this->requireProfile($tenantId)->enable($unit);
        $this->repository->save($tenantId, $profile);

        return $profile;
    }

    public function disable(string $tenantId, MeasurementUnit $unit): MeasurementUnitProfile
    {
        $profile = $this->requireProfile($tenantId)->disable($unit);
        $this->repository->save($tenantId, $profile);

        return $profile;
    }

    public function current(string $tenantId): ?MeasurementUnitProfile
    {
        return $this->repository->get($tenantId);
    }

    private function requireProfile(string $tenantId): MeasurementUnitProfile
    {
        return $this->repository->get($tenantId)
            ?? throw new LogicException('Measurement unit profile is not initialized for this tenant.');
    }
}
