<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePermission
{
    public function __construct(private AuthorizationService $authorization) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if ($user === null) {
            abort(401);
        }
        $context = $request->attributes->get('authorization_context', []);
        if (! is_array($context)) {
            $context = [];
        }
        if (! $this->authorization->allowsForContext((int) $user->getAuthIdentifier(), $permission, $context)) {
            abort(403, 'Permission denied.');
        }

        return $next($request);
    }
}
