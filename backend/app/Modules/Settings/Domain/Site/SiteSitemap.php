<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteSitemap
{
    public function __construct(
        public bool $enabled = true,
        public bool $includePages = true,
        public bool $includePosts = true,
        public bool $includeProducts = true,
        public bool $includeTaxonomies = true,
        public bool $includeMedia = false,
        public int $maxUrlsPerFile = 50000,
        public string $changeFrequency = 'weekly',
    ) {
        if ($maxUrlsPerFile < 1 || $maxUrlsPerFile > 50000) {
            throw new InvalidArgumentException('Sitemap URL limit must be between 1 and 50000.');
        }

        if (! in_array($changeFrequency, ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'], true)) {
            throw new InvalidArgumentException('Invalid sitemap change frequency.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'include_pages' => $this->includePages,
            'include_posts' => $this->includePosts,
            'include_products' => $this->includeProducts,
            'include_taxonomies' => $this->includeTaxonomies,
            'include_media' => $this->includeMedia,
            'max_urls_per_file' => $this->maxUrlsPerFile,
            'change_frequency' => $this->changeFrequency,
        ];
    }
}
