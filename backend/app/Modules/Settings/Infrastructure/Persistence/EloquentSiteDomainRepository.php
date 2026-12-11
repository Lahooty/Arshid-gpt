<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteDomainRepository;
use Modules\Settings\Domain\Site\SiteDomain;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteDomain;

final class EloquentSiteDomainRepository implements SiteDomainRepository
{
    public function get(): SiteDomain
    {
        $domain = TenantSiteDomain::query()->find(1);

        if ($domain === null) {
            return new SiteDomain('localhost');
        }

        return new SiteDomain(
            hostname: $domain->hostname,
            isPrimary: $domain->is_primary,
            httpsOnly: $domain->https_only,
            verificationMethod: $domain->verification_method,
            verificationToken: $domain->verification_token,
        );
    }

    public function save(SiteDomain $domain): void
    {
        TenantSiteDomain::query()->updateOrCreate(
            ['id' => 1],
            $domain->toArray(),
        );
    }
}
