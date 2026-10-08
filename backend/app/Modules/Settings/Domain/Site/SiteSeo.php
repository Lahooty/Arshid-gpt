<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

use InvalidArgumentException;

final readonly class SiteSeo
{
    public function __construct(
        public string $defaultTitle,
        public ?string $titleTemplate = null,
        public ?string $defaultDescription = null,
        public bool $indexable = true,
        public bool $followLinks = true,
        public ?string $canonicalBaseUrl = null,
        public ?string $socialImageUrl = null,
        public string $twitterCard = 'summary_large_image',
    ) {
        if (trim($defaultTitle) === '') {
            throw new InvalidArgumentException('Default SEO title is required.');
        }

        if ($canonicalBaseUrl !== null && filter_var($canonicalBaseUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Canonical base URL must be valid.');
        }

        if ($socialImageUrl !== null && filter_var($socialImageUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Social image URL must be valid.');
        }

        if (! in_array($twitterCard, ['summary', 'summary_large_image'], true)) {
            throw new InvalidArgumentException('Invalid Twitter card.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'default_title' => $this->defaultTitle,
            'title_template' => $this->titleTemplate,
            'default_description' => $this->defaultDescription,
            'indexable' => $this->indexable,
            'follow_links' => $this->followLinks,
            'canonical_base_url' => $this->canonicalBaseUrl,
            'social_image_url' => $this->socialImageUrl,
            'twitter_card' => $this->twitterCard,
        ];
    }
}
