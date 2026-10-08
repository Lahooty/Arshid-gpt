<?php

declare(strict_types=1);

namespace Modules\Settings\Application\Site;

use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;

final readonly class SelectSiteType
{
    public function __construct(private SiteProfileRepository $repository)
    {
    }

    public function execute(string $tenantId, SiteType $siteType): SiteCapabilityProfile
    {
        $profile = SiteCapabilityProfile::for($siteType);
        $this->repository->save($tenantId, $profile);

        return $profile;
    }

    public function current(string $tenantId): ?SiteCapabilityProfile
    {
        return $this->repository->get($tenantId);
    }
}
