<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteIdentity;

interface SiteIdentityRepository
{
    public function get(string $tenantId): SiteIdentity;

    public function save(string $tenantId, SiteIdentity $identity): void;
}
