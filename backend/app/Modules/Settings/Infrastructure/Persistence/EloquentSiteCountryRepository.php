<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteCountryRepository;
use Modules\Settings\Domain\Site\SiteCountry;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteCountry;

final class EloquentSiteCountryRepository implements SiteCountryRepository
{
    public function save(string $installationContext, SiteCountry $country): void
    {
        TenantSiteCountry::query()->updateOrCreate(['id' => 1], ['country_code' => $country->countryCode]);
    }

    public function get(string $installationContext): ?SiteCountry
    {
        $record = TenantSiteCountry::query()->find(1);

        return $record === null ? null : new SiteCountry($record->country_code);
    }
}
