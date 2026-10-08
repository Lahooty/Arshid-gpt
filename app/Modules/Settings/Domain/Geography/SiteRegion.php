<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Geography;

use InvalidArgumentException;
use Modules\Settings\Domain\Site\SiteCountryCode;

final readonly class SiteRegion
{
    public function __construct(
        public string $code,
        public string $name,
        public SiteCountryCode $countryCode,
        public ?string $parentCode = null,
    ) {
        if (trim($code) === '') {
            throw new InvalidArgumentException('Region code cannot be empty.');
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('Region name cannot be empty.');
        }

        if ($parentCode !== null && trim($parentCode) === '') {
            throw new InvalidArgumentException('Parent region code cannot be empty.');
        }
    }
}
