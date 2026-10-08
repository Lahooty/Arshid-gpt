<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteIdentityRepository;
use Modules\Settings\Domain\Site\SiteIdentity;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteIdentity;

final class EloquentSiteIdentityRepository implements SiteIdentityRepository
{
    public function get(string $tenantId): SiteIdentity
    {
        $identity = TenantSiteIdentity::query()
            ->where('tenant_id', $tenantId)
            ->first();

        if ($identity === null) {
            return new SiteIdentity(
                name: 'My Site',
                title: 'My Site',
            );
        }

        return new SiteIdentity(
            name: $identity->name,
            title: $identity->title,
            tagline: $identity->tagline,
            description: $identity->description,
            logoUrl: $identity->logo_url,
            faviconUrl: $identity->favicon_url,
            contactEmail: $identity->contact_email,
            contactPhone: $identity->contact_phone,
            address: $identity->address,
            status: $identity->status,
            maintenanceMessage: $identity->maintenance_message,
        );
    }

    public function save(string $tenantId, SiteIdentity $identity): void
    {
        TenantSiteIdentity::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            $identity->toArray(),
        );
    }
}
