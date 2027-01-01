<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Illuminate\Support\Facades\DB;
use Modules\Url\Domain\Redirect\RedirectRepository;
use Modules\Url\Domain\Url\UrlIdentity;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Symfony\Component\HttpFoundation\Response;

final readonly class UrlResolutionController
{
    public function __construct(private UrlIdentityRepository $identities, private RedirectRepository $redirects) {}

    public function canonical(string $contentType, string $slug, string $publicId): Response
    {
        // REQUEST_URI retains the trailing slash that route path helpers may normalize away.
        $requestUri = (string) request()->server->get('REQUEST_URI', '');
        $requestPath = parse_url($requestUri, PHP_URL_PATH);
        $path = is_string($requestPath) && $requestPath !== ''
            ? rawurldecode($requestPath)
            : sprintf('/%s/%s/%s', $contentType, $slug, $publicId);

        // Resolve canonical routes by their immutable public identity first. The stored
        // canonical_path is an index, not the authority for whether this identity exists.
        // The first URL segment can be a custom pattern prefix (for example, "docs"),
        // not the identity's content type. Public IDs are immutable and globally unique.
        $identity = $this->identities->findByPublicIdAnyType($publicId);
        if ($identity !== null && $path === $identity->canonicalPath()) {
            return $this->renderIdentity($identity);
        }

        return $this->resolvePath($path);
    }

    public function fallback(string $contentType, string $publicId): Response
    {
        $identity = $this->identities->findByPublicId($contentType, $publicId);
        if ($identity !== null) {
            return redirect($identity->canonicalPath(), 301);
        }

        return $this->resolvePath(sprintf('/%s/%s', $contentType, $publicId));
    }

    public function path(string $path): Response
    {
        // The caller supplies the authoritative path. Middleware invokes this before
        // Laravel's router can normalize a trailing slash, so re-reading the global
        // request here would discard the very path shape being resolved.
        $sourcePath = rawurldecode('/'.ltrim($path, '/'));
        $normalized = '/'.trim($sourcePath, '/');
        if (str_ends_with($sourcePath, '/') && $normalized !== '/') {
            $normalized .= '/';
        }

        return $this->resolvePath($normalized);
    }

    private function resolvePath(string $path): Response
    {
        $identity = $this->identities->findByCanonicalPath($path);
        if ($identity === null) {
            $alternatePath = str_ends_with($path, '/') ? rtrim($path, '/') : $path.'/';
            $alternateIdentity = $this->identities->findByCanonicalPath($alternatePath);
            if ($alternateIdentity !== null) {
                return redirect($alternateIdentity->canonicalPath(), 301);
            }
        }
        if ($identity !== null) {
            return $this->renderIdentity($identity);
        }

        $redirect = $this->redirects->findBySourcePath($path);
        if ($redirect !== null) {
            return redirect($redirect->destinationPath, $redirect->statusCode);
        }
        $segments = array_values(array_filter(explode('/', trim($path, '/'))));
        $publicId = end($segments);
        if (is_string($publicId) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $publicId)) {
            $identity = $this->identities->findByPublicIdAnyType($publicId);
            if ($identity !== null && $path !== $identity->canonicalPath()) {
                return redirect($identity->canonicalPath(), 301);
            }
        }
        abort(404);
    }

    private function renderIdentity(UrlIdentity $identity): Response
    {
        $deleted = DB::table('url_content_tombstones')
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
}
