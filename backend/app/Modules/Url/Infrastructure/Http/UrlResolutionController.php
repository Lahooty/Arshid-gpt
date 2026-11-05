<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Illuminate\Support\Facades\DB;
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
        return $this->resolvePath(sprintf('/%s/%s/%s', $contentType, $slug, $publicId));
    }

    public function fallback(string $contentType, string $publicId): Response
    {
        $tenantId = TenantId::fromRequest(request());
        $identity = $this->identities->findByPublicId($tenantId, $contentType, $publicId);

        if ($identity !== null) {
            return redirect($identity->canonicalPath(), 301);
        }

        return $this->resolvePath(sprintf('/%s/%s', $contentType, $publicId));
    }

    public function path(string $path): Response
    {
        $requestUri = (string) request()->server->get('REQUEST_URI', '');
        $requestPath = parse_url($requestUri, PHP_URL_PATH);
        $sourcePath = is_string($requestPath) && $requestPath !== ''
            ? rawurldecode($requestPath)
            : request()->getPathInfo();
        if ($sourcePath === '') {
            $sourcePath = $path;
        }
        $normalized = '/'.trim($sourcePath, '/');
        if (str_ends_with($sourcePath, '/') && $normalized !== '/') {
            $normalized .= '/';
        }

        return $this->resolvePath($normalized);
    }

    private function resolvePath(string $path): Response
    {
        $tenantId = TenantId::fromRequest(request());
        $identity = $this->identities->findByCanonicalPath($tenantId, $path);

        if ($identity === null) {
            $alternatePath = str_ends_with($path, '/') ? rtrim($path, '/') : $path.'/';
            $alternateIdentity = $this->identities->findByCanonicalPath($tenantId, $alternatePath);

            if ($alternateIdentity !== null) {
                return redirect($alternateIdentity->canonicalPath(), 301);
            }
        }

        if ($identity !== null) {
            $deleted = DB::table('url_content_tombstones')
                ->where('tenant_id', $tenantId)
                ->where('content_type', $identity->contentType)
                ->where('content_id', $identity->contentId)
                ->exists();

            if ($deleted) {
                return response()->json(['error' => 'content_gone'], 410);
            }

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

        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        $publicId = end($segments);

        if (is_string($publicId) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $publicId)) {
            $identity = $this->identities->findByPublicIdAnyType($tenantId, $publicId);

            if ($identity !== null && $path !== $identity->canonicalPath()) {
                return redirect($identity->canonicalPath(), 301);
            }
        }

        abort(404);
    }
}
