<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteCountry
{
    public string $countryCode;

    public function __construct(string $countryCode)
    {
        $normalizedCode = strtoupper($countryCode);

        if (SiteCountryCode::tryFrom($normalizedCode) === null) {
            throw new InvalidArgumentException('Country code must be one of the 195 supported countries.');
        }

        $this->countryCode = $normalizedCode;
    }
}
