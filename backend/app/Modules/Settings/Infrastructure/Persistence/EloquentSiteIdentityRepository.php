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
            name: (string) $identity->name,
            title: (string) $identity->title,
            tagline: $identity->tagline !== null ? (string) $identity->tagline : null,
            description: $identity->description !== null ? (string) $identity->description : null,
            logoUrl: $identity->logo_url !== null ? (string) $identity->logo_url : null,
            faviconUrl: $identity->favicon_url !== null ? (string) $identity->favicon_url : null,
            contactEmail: $identity->contact_email !== null ? (string) $identity->contact_email : null,
            contactPhone: $identity->contact_phone !== null ? (string) $identity->contact_phone : null,
            address: $identity->address !== null ? (string) $identity->address : null,
            status: (string) $identity->status,
            maintenanceMessage: $identity->maintenance_message !== null ? (string) $identity->maintenance_message : null,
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
