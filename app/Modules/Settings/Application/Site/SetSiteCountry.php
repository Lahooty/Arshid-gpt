<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Application\Measurement\ConfigureMeasurementUnits;
use Modules\Settings\Domain\Site\SiteCountry;

final readonly class SetSiteCountry
{
    public function __construct(
        private SiteCountryRepository $countries,
        private ConfigureMeasurementUnits $measurementUnits,
    ) {}

    public function execute(string $tenantId, string $countryCode): SiteCountry
    {
        $country = new SiteCountry(strtoupper($countryCode));
        $this->countries->save($tenantId, $country);

        // Country supplies the initial recommendation only. Existing manual
        // measurement choices are never overwritten by a country change.
        if ($this->measurementUnits->current($tenantId) === null) {
            $this->measurementUnits->initializeForCountry($tenantId, $country->countryCode);
        }

        return $country;
    }
}
