<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;

final readonly class SelectSiteType
{
    public function __construct(private SiteProfileRepository $profiles) {}

    public function execute(string $installationContext, SiteType $siteType): SiteCapabilityProfile
    {
        $profile = SiteCapabilityProfile::for($siteType);

        $this->profiles->save($installationContext, $profile);

        return $profile;
    }

    public function current(string $installationContext): ?SiteCapabilityProfile
    {
        return $this->profiles->get($installationContext);
    }
}
