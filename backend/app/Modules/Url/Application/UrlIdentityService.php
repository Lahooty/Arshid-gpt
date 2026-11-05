<?php

declare(strict_types=1);

namespace Modules\Url\Application;

use App\Support\Exceptions\ConflictException;
use App\Support\Exceptions\ResourceNotFoundException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Settings\Application\Url\TenantUrlSettingsRepository;
use Modules\Url\Domain\Redirect\Redirect;
use Modules\Url\Domain\Redirect\RedirectRepository;
use Modules\Url\Domain\Url\Slug;
use Modules\Url\Domain\Url\UrlIdentity;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Modules\Url\Domain\Url\UrlPattern;

final readonly class UrlIdentityService
{
    public function __construct(
        private UrlIdentityRepository $identities,
        private RedirectRepository $redirects,
        private TenantUrlSettingsRepository $urlSettings,
    ) {}

    /** @param array<string, mixed>|null $schema
     * @param array<string, string> $components
     */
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
        ?string $urlPattern = null,
        array $components = [],
        bool $lowercaseSlug = true,
    ): UrlIdentity {
        if ($this->identities->findByContentIdentity($tenantId, $contentType, $contentId) !== null) {
            throw new ConflictException('URL identity already exists for this content identity.');
        }

        $pattern = UrlPattern::fromString($urlPattern ?? UrlPattern::default()->template);
        $identity = new UrlIdentity(
            id: (string) Str::uuid(),
            tenantId: $tenantId,
            publicId: (string) Str::ulid(),
            contentType: $contentType,
            contentId: $contentId,
            slug: Slug::fromString($slug, $lowercaseSlug),
            isIndexable: $isIndexable,
            lastModifiedAt: new DateTimeImmutable,
            seoTitle: $seoTitle,
            metaDescription: $metaDescription,
            robots: $robots,
            ogTitle: $ogTitle,
            ogDescription: $ogDescription,
            schema: $schema,
            urlPattern: $pattern,
            components: $components,
        );

        $this->identities->save($identity);

        return $identity;
    }

    public function synchronizePublishedContent(
        string $tenantId,
        string $contentId,
        string $slug,
        string $seoTitle,
    ): UrlIdentity {
        return DB::transaction(function () use ($tenantId, $contentId, $slug, $seoTitle): UrlIdentity {
            $settings = $this->urlSettings->get($tenantId);
            $pagePattern = $settings->patterns['page'] ?? '/{slug}';
            $identityPattern = $pagePattern === '/{slug}'
                ? '/page/{slug}/{public_id}'
                : rtrim($pagePattern, '/').'/{public_id}';
            if ($settings->trailingSlashPolicy === 'always') {
                $identityPattern = rtrim($identityPattern, '/').'/';
            }
            $identity = $this->identities->findByContentIdentity($tenantId, 'page', $contentId);

            if ($identity === null) {
                return $this->register(
                    tenantId: $tenantId,
                    contentType: 'page',
                    contentId: $contentId,
                    slug: $slug,
                    isIndexable: true,
                    seoTitle: $seoTitle,
                    urlPattern: $identityPattern,
                    lowercaseSlug: $settings->lowercaseSlugs,
                );
            }

            $configuredPattern = UrlPattern::fromString($identityPattern);
            if ($identity->urlPattern->template !== $configuredPattern->template) {
                $identity = $this->changePattern($tenantId, $identity->id, $identityPattern);
            }

            if ($identity->slug->value !== Slug::fromString($slug, $settings->lowercaseSlugs)->value) {
                $identity = $this->changeSlug(
                    $tenantId,
                    $identity->id,
                    $slug,
                    $settings->redirectOnSlugChange,
                    $settings->lowercaseSlugs,
                );
            }

            $identity->seoTitle = $seoTitle;
            $identity->isIndexable = true;
            $identity->robots = null;
            $identity->lastModifiedAt = new DateTimeImmutable;
            $this->identities->save($identity);

            return $identity;
        });
    }

    public function unpublishContent(string $tenantId, string $contentId): void
    {
        DB::transaction(function () use ($tenantId, $contentId): void {
            $identity = $this->identities->findByContentIdentity($tenantId, 'page', $contentId);

            if ($identity === null) {
                return;
            }

            $identity->isIndexable = false;
            $identity->robots = 'noindex, nofollow';
            $identity->lastModifiedAt = new DateTimeImmutable;
            $this->identities->save($identity);
        });
    }

    public function deleteContent(string $tenantId, string $contentId): void
    {
        DB::transaction(function () use ($tenantId, $contentId): void {
            $identity = $this->identities->findByContentIdentity($tenantId, 'page', $contentId);

            DB::table('url_content_tombstones')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'content_type' => 'page',
                    'content_id' => $contentId,
                ],
                [
                    'deleted_at' => now(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );

            if ($identity === null) {
                return;
            }

            $identity->isIndexable = false;
            $identity->robots = 'noindex, nofollow';
            $identity->lastModifiedAt = new DateTimeImmutable;
            $this->identities->save($identity);
        });
    }

    public function changeSlug(
        string $tenantId,
        string $id,
        string $newSlug,
        bool $createRedirect = true,
        bool $lowercase = true,
    ): UrlIdentity {
        return DB::transaction(function () use ($tenantId, $id, $newSlug, $createRedirect, $lowercase): UrlIdentity {
            $identity = $this->identities->findById($tenantId, $id);

            if ($identity === null) {
                throw new ResourceNotFoundException('URL identity not found.');
            }

            $oldPath = $identity->changeSlug(Slug::fromString($newSlug, $lowercase));
            $newPath = $identity->canonicalPath();

            if ($createRedirect) {
                $this->recordRedirect($tenantId, $identity, $oldPath, $newPath);
            }
            $this->identities->save($identity);

            return $identity;
        });
    }

    /** @param array<string, string> $components */
    public function changePattern(
        string $tenantId,
        string $id,
        string $newPattern,
        array $components = [],
    ): UrlIdentity {
        return DB::transaction(function () use ($tenantId, $id, $newPattern, $components): UrlIdentity {
            $identity = $this->identities->findById($tenantId, $id);

            if ($identity === null) {
                throw new ResourceNotFoundException('URL identity not found.');
            }

            $oldPath = $identity->canonicalPath();
            $identity->changePattern(UrlPattern::fromString($newPattern), $components);
            $newPath = $identity->canonicalPath();

            $this->recordRedirect($tenantId, $identity, $oldPath, $newPath);
            $identity->lastModifiedAt = new DateTimeImmutable;
            $this->identities->save($identity);

            return $identity;
        });
    }

    private function recordRedirect(
        string $tenantId,
        UrlIdentity $identity,
        string $oldPath,
        string $newPath,
    ): void {
        if ($oldPath === $newPath) {
            return;
        }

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

            return;
        }

        if ($existing->destinationPath !== $newPath) {
            throw new ConflictException(
                'Redirect conflict detected; existing redirect history was not overwritten.',
            );
        }
    }
}
