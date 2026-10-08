<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Persistence;

use DateTimeImmutable;
use Modules\Url\Domain\Url\Slug;
use Modules\Url\Domain\Url\UrlIdentity;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Modules\Url\Domain\Url\UrlPattern;

final class EloquentUrlIdentityRepository implements UrlIdentityRepository
{
    public function save(UrlIdentity $identity): void
    {
        UrlIdentityModel::query()->updateOrCreate(
            [
                'id' => $identity->id,
                'tenant_id' => $identity->tenantId,
            ],
            [
                'public_id' => $identity->publicId,
                'content_type' => $identity->contentType,
                'content_id' => $identity->contentId,
                'slug' => $identity->slug->value,
                'canonical_path' => $identity->canonicalPath(),
                'is_indexable' => $identity->isIndexable,
                'last_modified_at' => $identity->lastModifiedAt,
                'seo_title' => $identity->seoTitle,
                'meta_description' => $identity->metaDescription,
                'robots' => $identity->robots,
                'og_title' => $identity->ogTitle,
                'og_description' => $identity->ogDescription,
                'schema_json' => $identity->schema,
                'url_pattern' => $identity->urlPattern->template,
                'components_json' => $identity->components,
            ],
        );
    }

    public function findById(string $tenantId, string $id): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByCanonicalPath(string $tenantId, string $path): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()
            ->where('tenant_id', $tenantId)
            ->where('canonical_path', $path)
            ->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByPublicId(
        string $tenantId,
        string $contentType,
        string $publicId,
    ): ?UrlIdentity {
        $model = UrlIdentityModel::query()
            ->where('tenant_id', $tenantId)
            ->where('content_type', $contentType)
            ->where('public_id', $publicId)
            ->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByPublicIdAnyType(string $tenantId, string $publicId): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()
            ->where('tenant_id', $tenantId)
            ->where('public_id', $publicId)
            ->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByContentIdentity(
        string $tenantId,
        string $contentType,
        string $contentId,
    ): ?UrlIdentity {
        $model = UrlIdentityModel::query()
            ->where('tenant_id', $tenantId)
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->first();

        return $model === null ? null : $this->map($model);
    }

    public function indexable(string $tenantId, ?string $contentType = null): array
    {
        $query = UrlIdentityModel::query()
            ->where('tenant_id', $tenantId)
            ->where('is_indexable', true);

        if ($contentType !== null) {
            $query->where('content_type', $contentType);
        }

        return $query
            ->orderBy('canonical_path')
            ->get()
            ->map(fn (UrlIdentityModel $model): UrlIdentity => $this->map($model))
            ->all();
    }

    private function map(UrlIdentityModel $model): UrlIdentity
    {
        $lastModifiedAt = $model->last_modified_at === null
            ? new DateTimeImmutable
            : new DateTimeImmutable((string) $model->last_modified_at);

        $schema = $model->schema_json;

        if (is_string($schema)) {
            $decoded = json_decode($schema, true);
            $schema = is_array($decoded) ? $decoded : null;
        }

        $components = $model->components_json;

        if (is_string($components)) {
            $decoded = json_decode($components, true);
            $components = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($components)) {
            $components = [];
        }

        return new UrlIdentity(
            id: (string) $model->id,
            tenantId: (string) $model->tenant_id,
            publicId: (string) $model->public_id,
            contentType: (string) $model->content_type,
            contentId: (string) $model->content_id,
            slug: Slug::fromString((string) $model->slug),
            isIndexable: (bool) $model->is_indexable,
            lastModifiedAt: $lastModifiedAt,
            seoTitle: $model->seo_title,
            metaDescription: $model->meta_description,
            robots: $model->robots,
            ogTitle: $model->og_title,
            ogDescription: $model->og_description,
            schema: $schema,
            urlPattern: UrlPattern::fromString((string) $model->url_pattern),
            components: $components,
        );
    }
}
