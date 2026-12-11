<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteProfile;

final class EloquentSiteProfileRepository implements SiteProfileRepository
{
    public function save(string $installationContext, SiteCapabilityProfile $profile): void
    {
        TenantSiteProfile::query()->updateOrCreate(
            ['id' => 1],
            ['site_type' => $profile->siteType->value, 'capabilities' => $profile->capabilityValues()],
        );
    }

    public function get(string $installationContext): ?SiteCapabilityProfile
    {
        $model = TenantSiteProfile::query()->find(1);

        return $model === null ? null : SiteCapabilityProfile::fromStored(
            SiteType::from($model->site_type),
            $model->capabilities ?? [],
        );
    }
}
