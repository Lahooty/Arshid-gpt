<?php

declare(strict_types=1);

namespace Modules\Url\Domain\Url;

interface UrlIdentityRepository
{
    public function save(UrlIdentity $identity): void;

    public function findById(string $id): ?UrlIdentity;

    public function findByIdForUpdate(string $id): ?UrlIdentity;

    public function findByCanonicalPath(string $path): ?UrlIdentity;

    public function findByPublicId(string $contentType, string $publicId): ?UrlIdentity;

    public function findByPublicIdAnyType(string $publicId): ?UrlIdentity;

    public function findByContentIdentity(string $contentType, string $contentId): ?UrlIdentity;

    public function findByContentIdentityForUpdate(string $contentType, string $contentId): ?UrlIdentity;

    public function recordContentTombstone(string $contentType, string $contentId): void;

    /** @return list<UrlIdentity> */
    public function indexable(?string $contentType = null): array;
}
