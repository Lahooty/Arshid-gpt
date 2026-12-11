<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

use DateTimeImmutable;
use InvalidArgumentException;

final class UrlIdentity
{
    public UrlPattern $urlPattern;

    /**
     * @param array<string, mixed>|null $schema
     * @param array<string, string> $components
     */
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
        ?UrlPattern $urlPattern = null,
        public array $components = [],
    ) {
        if ($tenantId === '' || $publicId === '' || $contentId === '') {
            throw new InvalidArgumentException('Tenant, public identity and content identity are required.');
        }

        if (! preg_match('/^[a-z0-9][a-z0-9-]*$/', $contentType)) {
            throw new InvalidArgumentException('Content type must be lowercase kebab-case.');
        }

        $this->urlPattern = UrlPattern::fromString(
            ($urlPattern ?? UrlPattern::default())->template,
        );
        $this->ensureTimeComponents();
    }

    public function canonicalPath(): string
    {
        return $this->urlPattern->render($this->urlValues());
    }

    public function fallbackPath(): string
    {
        return sprintf('/%s/%s', $this->contentType, $this->publicId);
    }

    public function changeSlug(Slug $slug): string
    {
        $oldPath = $this->canonicalPath();

        $this->slug = $slug;
        $this->lastModifiedAt = new DateTimeImmutable;

        return $oldPath;
    }

    /** @param array<string, string> $components */
    public function changePattern(UrlPattern $pattern, array $components = []): void
    {
        $this->urlPattern = $pattern;
        $this->components = $components;
        $this->ensureTimeComponents();
    }

    /** @return array<string, string> */
    private function urlValues(): array
    {
        return array_merge(
            [
                'content_type' => $this->contentType,
                'slug' => $this->slug->value,
                'public_id' => $this->publicId,
            ],
            $this->components,
        );
    }

    private function ensureTimeComponents(): void
    {
        $date = $this->lastModifiedAt ?? new DateTimeImmutable;

        foreach ([
            'year' => $date->format('Y'),
            'month' => $date->format('m'),
            'day' => $date->format('d'),
            'hour' => $date->format('H'),
            'minute' => $date->format('i'),
            'second' => $date->format('s'),
        ] as $token => $value) {
            if (in_array($token, $this->urlPattern->tokens(), true) && ! isset($this->components[$token])) {
                $this->components[$token] = $value;
            }
        }
    }
}
