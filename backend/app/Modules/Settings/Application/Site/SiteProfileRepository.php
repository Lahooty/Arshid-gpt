<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteCapabilityProfile;

interface SiteProfileRepository
{
    public function save(string $installationContext, SiteCapabilityProfile $profile): void;

    public function get(string $installationContext): ?SiteCapabilityProfile;
}
