<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Modules\Settings\Application\Site\SiteIdentityRepository;
use Modules\Settings\Domain\Site\SiteIdentity;
use Modules\Settings\Infrastructure\Persistence\Models\SiteIdentityRecord;

final class EloquentSiteIdentityRepository implements SiteIdentityRepository
{
    public function get(): SiteIdentity
    {
        $identity = SiteIdentityRecord::query()->find(1);

        return $identity === null
            ? new SiteIdentity(name: 'My Site', title: 'My Site')
            : $this->toDomain($identity);
    }

    /** @param array<string, mixed> $attributes */
    public function update(array $attributes): SiteIdentity
    {
        return DB::transaction(function () use ($attributes): SiteIdentity {
            DB::table('site_identities')->insertOrIgnore([
                'id' => 1,
                'name' => 'My Site',
                'title' => 'My Site',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $record = SiteIdentityRecord::query()
                ->whereKey(1)
                ->lockForUpdate()
                ->firstOrFail();

            $current = $this->toDomain($record)->toArray();
            $merged = array_replace($current, $attributes);

            $identity = new SiteIdentity(
                name: (string) $merged['name'],
                title: (string) $merged['title'],
                tagline: $merged['tagline'] !== null ? (string) $merged['tagline'] : null,
                description: $merged['description'] !== null ? (string) $merged['description'] : null,
                logoUrl: $merged['logo_url'] !== null ? (string) $merged['logo_url'] : null,
                faviconUrl: $merged['favicon_url'] !== null ? (string) $merged['favicon_url'] : null,
                contactEmail: $merged['contact_email'] !== null ? (string) $merged['contact_email'] : null,
                contactPhone: $merged['contact_phone'] !== null ? (string) $merged['contact_phone'] : null,
                address: $merged['address'] !== null ? (string) $merged['address'] : null,
                status: (string) $merged['status'],
                maintenanceMessage: $merged['maintenance_message'] !== null ? (string) $merged['maintenance_message'] : null,
            );

            $record->forceFill($identity->toArray())->save();

            return $identity;
        });
    }

    public function save(SiteIdentity $identity): void
    {
        $this->update($identity->toArray());
    }

    private function toDomain(SiteIdentityRecord $record): SiteIdentity
    {
        return new SiteIdentity(
            name: (string) $record->name,
            title: (string) $record->title,
            tagline: $record->tagline !== null ? (string) $record->tagline : null,
            description: $record->description !== null ? (string) $record->description : null,
            logoUrl: $record->logo_url !== null ? (string) $record->logo_url : null,
            faviconUrl: $record->favicon_url !== null ? (string) $record->favicon_url : null,
            contactEmail: $record->contact_email !== null ? (string) $record->contact_email : null,
            contactPhone: $record->contact_phone !== null ? (string) $record->contact_phone : null,
            address: $record->address !== null ? (string) $record->address : null,
            status: (string) $record->status,
            maintenanceMessage: $record->maintenance_message !== null ? (string) $record->maintenance_message : null,
        );
    }
}
