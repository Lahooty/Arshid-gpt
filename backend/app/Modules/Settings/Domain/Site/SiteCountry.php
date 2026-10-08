<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteCountry
{
    public function __construct(public string $countryCode)
    {
        if (preg_match('/^[A-Z]{2}$/', $countryCode) !== 1) {
            throw new InvalidArgumentException('Country code must be an ISO 3166-1 alpha-2 code.');
        }
    }
}
