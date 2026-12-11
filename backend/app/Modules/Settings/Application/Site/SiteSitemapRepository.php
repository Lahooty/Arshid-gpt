<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteSitemap;

interface SiteSitemapRepository
{
    public function get(): SiteSitemap;

    public function save(SiteSitemap $sitemap): void;
}
