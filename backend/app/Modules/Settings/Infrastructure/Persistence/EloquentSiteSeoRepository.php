<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteSeoRepository;
use Modules\Settings\Domain\Site\SiteSeo;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteSeo;

final class EloquentSiteSeoRepository implements SiteSeoRepository
{
    public function get(string $tenantId): SiteSeo
    {
        $seo = TenantSiteSeo::query()->where('tenant_id', $tenantId)->first();

        if ($seo === null) {
            return new SiteSeo('Arshida');
        }

        return new SiteSeo(
            defaultTitle: $seo->default_title,
            titleTemplate: $seo->title_template,
            defaultDescription: $seo->default_description,
            indexable: $seo->indexable,
            followLinks: $seo->follow_links,
            canonicalBaseUrl: $seo->canonical_base_url,
            socialImageUrl: $seo->social_image_url,
            twitterCard: $seo->twitter_card,
        );
    }

    public function save(string $tenantId, SiteSeo $seo): void
    {
        TenantSiteSeo::query()->updateOrCreate(
            ['tenant_id' => $tenantId],
            $seo->toArray(),
        );
    }
}
