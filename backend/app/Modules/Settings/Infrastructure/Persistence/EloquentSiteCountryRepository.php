<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteCountryRepository;
use Modules\Settings\Domain\Site\SiteCountry;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteCountry;

final class EloquentSiteCountryRepository implements SiteCountryRepository
{
    public function save(string $tenantId, SiteCountry $country): void
    {
        TenantSiteCountry::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            ['country_code' => $country->countryCode],
        );
    }

    public function get(string $tenantId): ?SiteCountry
    {
        $record = TenantSiteCountry::query()->where('tenant_id', $tenantId)->first();

        return $record === null ? null : new SiteCountry($record->country_code);
    }
}
