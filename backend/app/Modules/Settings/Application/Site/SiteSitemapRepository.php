<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteSitemap;

interface SiteSitemapRepository
{
    public function get(string $tenantId): SiteSitemap;

    public function save(string $tenantId, SiteSitemap $sitemap): void;
}
