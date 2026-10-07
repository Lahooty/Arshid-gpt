<?php

declare(strict_types=1);

namespace Modules\Url\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Url\Domain\Redirect\Redirect;
use Modules\Url\Domain\Redirect\RedirectRepository;
use Modules\Url\Domain\Url\Slug;
use Modules\Url\Domain\Url\UrlIdentity;
use Modules\Url\Domain\Url\UrlIdentityRepository;

final readonly class UrlIdentityService
{
    public function __construct(
        private UrlIdentityRepository $identities,
        private RedirectRepository $redirects,
    ) {}

    /** @param array<string, mixed>|null $schema */
    public function register(
        string $tenantId,
        string $contentType,
        string $contentId,
        string $slug,
        bool $isIndexable = true,
        ?string $seoTitle = null,
        ?string $metaDescription = null,
        ?string $robots = null,
        ?string $ogTitle = null,
        ?string $ogDescription = null,
        ?array $schema = null,
    ): UrlIdentity {
        if ($this->identities->findByContentIdentity($tenantId, $contentType, $contentId) !== null) {
            throw new \DomainException('URL identity already exists for this content identity.');
        }

        $identity = new UrlIdentity(
            id: (string) Str::uuid(),
            tenantId: $tenantId,
            publicId: (string) Str::ulid(),
            contentType: $contentType,
            contentId: $contentId,
            slug: Slug::fromString($slug),
            isIndexable: $isIndexable,
            lastModifiedAt: new \DateTimeImmutable,
            seoTitle: $seoTitle,
            metaDescription: $metaDescription,
            robots: $robots,
            ogTitle: $ogTitle,
            ogDescription: $ogDescription,
            schema: $schema,
        );

        $this->identities->save($identity);

        return $identity;
    }

    public function changeSlug(
        string $tenantId,
        string $id,
        string $newSlug,
    ): UrlIdentity {
        return DB::transaction(function () use ($tenantId, $id, $newSlug): UrlIdentity {
            $identity = $this->identities->findById($tenantId, $id);

            if ($identity === null) {
                throw new \DomainException('URL identity not found.');
            }

            $oldPath = $identity->changeSlug(Slug::fromString($newSlug));
            $newPath = $identity->canonicalPath();

            if ($oldPath !== $newPath) {
                $existing = $this->redirects->findBySourcePath($tenantId, $oldPath);

                if ($existing === null) {
                    $this->redirects->save(
                        new Redirect(
                            (string) Str::uuid(),
                            $tenantId,
                            $oldPath,
                            $newPath,
                            301,
                            $identity->id,
                        ),
                    );
                } elseif ($existing->destinationPath !== $newPath) {
                    throw new \DomainException(
                        'Redirect conflict detected; existing redirect history was not overwritten.',
                    );
                }
            }

            $this->identities->save($identity);

            return $identity;
        });
    }
}
