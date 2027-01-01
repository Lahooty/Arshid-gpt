<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Symfony\Component\HttpFoundation\Response;

final class EnsureMediaLibraryPermission
{
    private const OWNER_SCOPED_USER_ACTIONS = [
        'assets.view',
        'assets.update',
        'assets.delete',
        'assets.restore',
        'assets.versions.delete',
    ];

    private const ACTIONS = [
        'assets.view',
        'assets.create',
        'assets.update',
        'assets.delete',
        'assets.restore',
        'assets.manage',
        'assets.view_all',
        'assets.purge',
        'assets.versions.delete',
        'folders.view',
        'folders.manage',
        'watermarks.view',
        'watermarks.manage',
    ];

    public function __construct(
        private AuthorizationService $authorization,
    ) {}

    public function handle(Request $request, Closure $next, string $action): Response
    {
        $library = (string) $request->route('library', '');

        if (! in_array($library, ['site', 'user'], true) || ! in_array($action, self::ACTIONS, true)) {
            abort(404);
        }

        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        // Personal Gallery operations are self-service. Their controllers scope
        // every asset query to the authenticated owner; cross-owner IDs therefore
        // resolve as not found. Administrative listing and transfer actions remain
        // permission-gated through assets.view_all / assets.manage.
        if ($library === 'user' && (
            $action === 'assets.create'
            || in_array($action, self::OWNER_SCOPED_USER_ACTIONS, true)
        )) {
            return $next($request);
        }

        $permission = $library.'_media.'.$action;

        $context = $request->attributes->get('authorization_context', []);
        if (! is_array($context)) {
            $context = [];
        }

        if (! $this->authorization->allowsForContext(
            (int) $user->getAuthIdentifier(),
            $permission,
            $context,
        )) {
            abort(403, 'Permission denied.');
        }

        return $next($request);
    }
}
