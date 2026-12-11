<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteCountry;

interface SiteCountryRepository
{
    public function save(string $installationContext, SiteCountry $country): void;

    public function get(string $installationContext): ?SiteCountry;
}
