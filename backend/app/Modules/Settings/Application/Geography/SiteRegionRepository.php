<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Geography;

use Modules\Settings\Domain\Geography\SiteRegion;
use Modules\Settings\Domain\Site\SiteCountryCode;

interface SiteRegionRepository
{
    /** @return list<SiteRegion> */
    public function forCountry(SiteCountryCode $countryCode): array;
}
