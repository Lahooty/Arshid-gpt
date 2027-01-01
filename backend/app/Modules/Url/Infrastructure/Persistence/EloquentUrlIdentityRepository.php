<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Persistence;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Url\Domain\Url\Slug;
use Modules\Url\Domain\Url\UrlIdentity;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Modules\Url\Domain\Url\UrlPattern;

final class EloquentUrlIdentityRepository implements UrlIdentityRepository
{
    public function save(UrlIdentity $identity): void
    {
        UrlIdentityModel::query()->updateOrCreate(['id' => $identity->id], [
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
        ]);
    }

    public function findById(string $id): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()->whereKey($id)->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByIdForUpdate(string $id): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()->whereKey($id)->lockForUpdate()->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByCanonicalPath(string $path): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()->where('canonical_path', $path)->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByPublicId(string $contentType, string $publicId): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()->where('content_type', $contentType)->where('public_id', $publicId)->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByPublicIdAnyType(string $publicId): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()->where('public_id', $publicId)->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByContentIdentity(string $contentType, string $contentId): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()->where('content_type', $contentType)->where('content_id', $contentId)->first();

        return $model === null ? null : $this->map($model);
    }

    public function findByContentIdentityForUpdate(string $contentType, string $contentId): ?UrlIdentity
    {
        $model = UrlIdentityModel::query()
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->lockForUpdate()
            ->first();

        return $model === null ? null : $this->map($model);
    }

    public function recordContentTombstone(string $contentType, string $contentId): void
    {
        $now = now();
        DB::table('url_content_tombstones')->insertOrIgnore([
            'content_type' => $contentType,
            'content_id' => $contentId,
            'deleted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('url_content_tombstones')
            ->where('content_type', $contentType)
            ->where('content_id', $contentId)
            ->update([
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);
    }

    public function indexable(?string $contentType = null): array
    {
        $query = UrlIdentityModel::query()->where('is_indexable', true);
        if ($contentType !== null) {
            $query->where('content_type', $contentType);
        }

        return $query->orderBy('canonical_path')->get()
            ->map(fn (UrlIdentityModel $model): UrlIdentity => $this->map($model))->all();
    }

    private function map(UrlIdentityModel $model): UrlIdentity
    {
        $lastModifiedAt = $model->last_modified_at === null ? new DateTimeImmutable : new DateTimeImmutable((string) $model->last_modified_at);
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
