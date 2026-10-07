<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Modules\Url\Domain\Redirect\RedirectRepository;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Symfony\Component\HttpFoundation\Response;

final readonly class UrlResolutionController
{
    public function __construct(
        private UrlIdentityRepository $identities,
        private RedirectRepository $redirects,
    ) {}

    public function canonical(
        string $contentType,
        string $slug,
        string $publicId,
    ): Response {
        $tenantId = TenantId::fromRequest(request());
        $path = sprintf('/%s/%s/%s', $contentType, $slug, $publicId);
        $identity = $this->identities->findByCanonicalPath($tenantId, $path);

        if ($identity !== null) {
            return response()->json([
                'canonical_url' => $identity->canonicalPath(),
                'public_id' => $identity->publicId,
                'content_type' => $identity->contentType,
                'indexable' => $identity->isIndexable,
                'seo' => [
                    'title' => $identity->seoTitle,
                    'description' => $identity->metaDescription,
                    'robots' => $identity->robots,
                    'og_title' => $identity->ogTitle,
                    'og_description' => $identity->ogDescription,
                    'schema' => $identity->schema,
                ],
            ]);
        }

        $redirect = $this->redirects->findBySourcePath($tenantId, $path);

        if ($redirect !== null) {
            return redirect($redirect->destinationPath, $redirect->statusCode);
        }

        abort(404);
    }

    public function fallback(string $contentType, string $publicId): Response
    {
        $tenantId = TenantId::fromRequest(request());
        $identity = $this->identities->findByPublicId($tenantId, $contentType, $publicId);

        if ($identity !== null) {
            return redirect($identity->canonicalPath(), 301);
        }

        abort(404);
    }
}
