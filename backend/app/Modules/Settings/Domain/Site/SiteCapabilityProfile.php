<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteCapabilityProfile
{
    /** @param list<Capability> $capabilities */
    public function __construct(
        public SiteType $siteType,
        public array $capabilities,
    ) {
        if ($capabilities === []) {
            throw new InvalidArgumentException('A site capability profile must contain at least one capability.');
        }
    }

    public static function for(SiteType $siteType): self
    {
        $capabilities = match ($siteType) {
            SiteType::PERSONAL, SiteType::CORPORATE, SiteType::INFORMATIONAL => [
                Capability::PAGES,
                Capability::BLOG,
            ],
            SiteType::NEWS => [
                Capability::PAGES,
                Capability::BLOG,
            ],
            SiteType::EDUCATION => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::EDUCATION,
            ],
            SiteType::COMMERCE => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::COMMERCE,
            ],
            SiteType::SERVICE => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::SERVICE,
            ],
            SiteType::RESERVATION => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::SERVICE,
                Capability::RESERVATION,
            ],
        };

        return new self($siteType, $capabilities);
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

    public function has(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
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

