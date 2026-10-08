<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteProfile;

final class EloquentSiteProfileRepository implements SiteProfileRepository
{
    public function save(string $tenantId, SiteCapabilityProfile $profile): void
    {
        TenantSiteProfile::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            [
                'site_type' => $profile->siteType->value,
                'capabilities' => $profile->capabilityValues(),
            ],
        );
    }

    public function get(string $tenantId): ?SiteCapabilityProfile
    {
        $model = TenantSiteProfile::query()
            ->where('tenant_id', $tenantId)
            ->first();

        if ($model === null) {
            return null;
        }

        return SiteCapabilityProfile::fromStored(
            SiteType::from($model->site_type),
            $model->capabilities ?? [],
        );
    }
}
