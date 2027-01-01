<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Url\Domain\Url\UrlIdentityRepository;
use Modules\Url\Infrastructure\Http\UrlResolutionController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve known public URL identities before Laravel's router normalizes a
 * trailing slash while matching routes.
 */
final readonly class ResolveCanonicalUrlBeforeRouting
{
    public function __construct(
        private UrlIdentityRepository $identities,
        private UrlResolutionController $resolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true) || $request->is('api/*')) {
            return $next($request);
        }

        $requestUri = (string) $request->server->get('REQUEST_URI', '');
        $requestPath = parse_url($requestUri, PHP_URL_PATH);

        if (! is_string($requestPath) || $requestPath === '') {
            return $next($request);
        }

        $segments = explode('/', trim($requestPath, '/'));
        $publicId = rawurldecode((string) end($segments));

        if (preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $publicId) !== 1) {
            return $next($request);
        }

        if ($this->identities->findByPublicIdAnyType($publicId) === null) {
            return $next($request);
        }

        return $this->resolver->path(trim($requestPath, '/'));
    }
}
