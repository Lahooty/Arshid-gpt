<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteCapabilityProfile
{
    /** @param list<Capability> $capabilities */
    private function __construct(
        public SiteType $siteType,
        public array $capabilities,
    ) {}

    public static function for(SiteType $siteType): self
    {
        return new self($siteType, $siteType->capabilities());
    }

    public function has(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    public function enable(Capability $capability): self
    {
        if ($this->has($capability)) {
            return $this;
        }

        $siteSpecific = [
            Capability::COMMERCE,
            Capability::SERVICE,
            Capability::EDUCATION,
            Capability::NEWS,
        ];

        if (in_array($capability, $siteSpecific, true)
            && ! in_array($capability, $this->siteType->capabilities(), true)) {
            throw new InvalidArgumentException('A site profile cannot enable a capability owned by another site type.');
        }

        if (! $capability->requiresExplicitEnablement()) {
            throw new InvalidArgumentException('This capability is not available as an optional profile capability.');
        }

        return new self($this->siteType, [...$this->capabilities, $capability]);
    }

    /** @return list<string> */
    public function capabilityValues(): array
    {
        return array_map(
            static fn (Capability $capability): string => $capability->value,
            $this->capabilities,
        );
    }

    /** @param array<array-key, mixed> $capabilities */
    public static function fromStored(SiteType $siteType, array $capabilities): self
    {
        $resolved = array_values(array_map(
            static function (mixed $value): Capability {
                if (! is_string($value)) {
                    throw new InvalidArgumentException('Capability values must be strings.');
                }

                return Capability::from($value);
            },
            $capabilities,
        ));

        $values = array_map(static fn (Capability $capability): string => $capability->value, $resolved);
        if (count($values) !== count(array_unique($values))) {
            throw new InvalidArgumentException('Stored capability profiles cannot contain duplicates.');
        }

        $required = array_map(
            static fn (Capability $capability): string => $capability->value,
            $siteType->capabilities(),
        );
        if (array_diff($required, $values) !== []) {
            throw new InvalidArgumentException('Stored capability profile is missing required site-type capabilities.');
        }

        $siteSpecific = ['commerce', 'service', 'education', 'news'];
        $storedSpecific = array_values(array_intersect($values, $siteSpecific));
        $requiredSpecific = array_values(array_intersect($required, $siteSpecific));
        if (array_diff($storedSpecific, $requiredSpecific) !== []) {
            throw new InvalidArgumentException('Stored capability profile contains a capability owned by another site type.');
        }

        return new self($siteType, $resolved);
    }
}
