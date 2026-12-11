<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence;

use Modules\Settings\Application\Site\SiteSitemapRepository;
use Modules\Settings\Domain\Site\SiteSitemap;
use Modules\Settings\Infrastructure\Persistence\Models\TenantSiteSitemap;

final class EloquentSiteSitemapRepository implements SiteSitemapRepository
{
    public function get(): SiteSitemap
    {
        $sitemap = TenantSiteSitemap::query()->find(1);

        if ($sitemap === null) {
            return new SiteSitemap;
        }

        return new SiteSitemap(
            enabled: $sitemap->enabled,
            includePages: $sitemap->include_pages,
            includePosts: $sitemap->include_posts,
            includeProducts: $sitemap->include_products,
            includeTaxonomies: $sitemap->include_taxonomies,
            includeMedia: $sitemap->include_media,
            maxUrlsPerFile: $sitemap->max_urls_per_file,
            changeFrequency: $sitemap->change_frequency,
        );
    }

    public function save(SiteSitemap $sitemap): void
    {
        TenantSiteSitemap::query()->updateOrCreate(
            ['id' => 1],
            $sitemap->toArray(),
        );
    }
}
