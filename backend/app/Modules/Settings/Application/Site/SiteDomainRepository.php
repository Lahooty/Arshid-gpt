<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteDomain;

interface SiteDomainRepository
{
    public function get(string $tenantId): SiteDomain;

    public function save(string $tenantId, SiteDomain $domain): void;
}
