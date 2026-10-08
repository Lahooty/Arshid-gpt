<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Measurement;

use InvalidArgumentException;

final readonly class MeasurementUnitProfile
{
    /** @param list<MeasurementUnit> $enabledUnits */
    public function __construct(
        public string $countryCode,
        public MeasurementSystem $system,
        private array $enabledUnits,
    ) {
        if ($this->countryCode === '') {
            throw new InvalidArgumentException('Country code is required.');
        }

        if ($this->enabledUnits === []) {
            throw new InvalidArgumentException('At least one measurement unit must be enabled.');
        }
    }

    /** @return list<MeasurementUnit> */
    public function enabledUnits(): array
    {
        return $this->enabledUnits;
    }

    public function has(MeasurementUnit $unit): bool
    {
        return in_array($unit, $this->enabledUnits, true);
    }

    public function enable(MeasurementUnit $unit): self
    {
        if ($this->has($unit)) {
            return $this;
        }

        return new self(
            $this->countryCode,
            MeasurementSystem::CUSTOM,
            [...$this->enabledUnits, $unit],
        );
    }

    public function disable(MeasurementUnit $unit): self
    {
        $units = array_values(array_filter(
            $this->enabledUnits,
            static fn (MeasurementUnit $enabled): bool => $enabled !== $unit,
        ));

        return new self($this->countryCode, MeasurementSystem::CUSTOM, $units);
    }

    /** @return list<string> */
    public function unitValues(): array
    {
        return array_map(
            static fn (MeasurementUnit $unit): string => $unit->value,
            $this->enabledUnits,
        );
    }
}
