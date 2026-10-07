<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

use DateTimeImmutable;
use InvalidArgumentException;

final class UrlIdentity
{
    /** @param array<string, mixed>|null $schema */
    public function __construct(
        public readonly string $id,
        public readonly string $tenantId,
        public readonly string $publicId,
        public readonly string $contentType,
        public readonly string $contentId,
        public Slug $slug,
        public bool $isIndexable = true,
        public ?DateTimeImmutable $lastModifiedAt = null,
        public ?string $seoTitle = null,
        public ?string $metaDescription = null,
        public ?string $robots = null,
        public ?string $ogTitle = null,
        public ?string $ogDescription = null,
        public ?array $schema = null,
    ) {
        if ($tenantId === '' || $publicId === '' || $contentId === '') {
            throw new InvalidArgumentException('Tenant, public identity and content identity are required.');
        }

        if (! preg_match('/^[a-z0-9][a-z0-9-]*$/', $contentType)) {
            throw new InvalidArgumentException('Content type must be lowercase kebab-case.');
        }
    }

    public function canonicalPath(): string
    {
        return sprintf(
            '/%s/%s/%s',
            $this->contentType,
            $this->slug->value,
            $this->publicId,
        );
    }

    public function fallbackPath(): string
    {
        return sprintf(
            '/%s/%s',
            $this->contentType,
            $this->publicId,
        );
    }

    public function changeSlug(Slug $slug): string
    {
        $oldPath = $this->canonicalPath();

        $this->slug = $slug;
        $this->lastModifiedAt = new DateTimeImmutable;

        return $oldPath;
    }
}
