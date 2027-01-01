<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteIdentity;

interface SiteIdentityRepository
{
    public function get(): SiteIdentity;

    /** @param array<string, mixed> $attributes */
    public function update(array $attributes): SiteIdentity;

    public function save(SiteIdentity $identity): void;
}
