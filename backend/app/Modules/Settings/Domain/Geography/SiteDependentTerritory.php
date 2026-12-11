<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Geography;

use InvalidArgumentException;
use Modules\Settings\Domain\Site\SiteCountryCode;

final readonly class SiteDependentTerritory
{
    public function __construct(
        public string $code,
        public string $name,
        public SiteCountryCode $administeringCountryCode,
    ) {
        if (trim($code) === '') {
            throw new InvalidArgumentException('Territory code cannot be empty.');
        }

        if (trim($name) === '') {
            throw new InvalidArgumentException('Territory name cannot be empty.');
        }
    }
}
