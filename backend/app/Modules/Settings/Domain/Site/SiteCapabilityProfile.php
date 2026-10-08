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
        if ($capability->requiresExplicitEnablement() || ! $this->has($capability)) {
            return new self($this->siteType, [...$this->capabilities, $capability]);
        }

        return $this;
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

        return new self($siteType, $resolved);
    }
}
