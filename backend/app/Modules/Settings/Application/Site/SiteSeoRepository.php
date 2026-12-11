<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteSeo;

interface SiteSeoRepository
{
    public function get(string $tenantId): SiteSeo;

    public function save(string $tenantId, SiteSeo $seo): void;
}
