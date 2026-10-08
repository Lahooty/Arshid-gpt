<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

interface UrlIdentityRepository
{
    public function save(UrlIdentity $identity): void;

    public function findById(string $tenantId, string $id): ?UrlIdentity;

    public function findByCanonicalPath(string $tenantId, string $path): ?UrlIdentity;

    public function findByPublicId(string $tenantId, string $contentType, string $publicId): ?UrlIdentity;

    public function findByPublicIdAnyType(string $tenantId, string $publicId): ?UrlIdentity;

    public function findByContentIdentity(string $tenantId, string $contentType, string $contentId): ?UrlIdentity;

    /** @return list<UrlIdentity> */
    public function indexable(string $tenantId, ?string $contentType = null): array;
}
