<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteSeo;

interface SiteSeoRepository
{
    public function get(): SiteSeo;

    public function save(SiteSeo $seo): void;
}
