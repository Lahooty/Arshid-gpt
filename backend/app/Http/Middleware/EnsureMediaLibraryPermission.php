<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Symfony\Component\HttpFoundation\Response;

final class EnsureMediaLibraryPermission
{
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
        private CurrentAccount $accounts,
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

        $account = $this->accounts->forUser((int) $user->getAuthIdentifier());

        if ($account === null) {
            abort(403, 'Account access denied.');
        }

        // Personal Gallery uploads belong to the authenticated user and do not require
        // a separately delegated media permission. The controller always scopes the
        // created asset to this user's own account and owner_user_id.
        if ($library === 'user' && $action === 'assets.create') {
            return $next($request);
        }

        $permission = $library.'_media.'.$action;

        $context = $request->attributes->get('authorization_context', []);
        if (! is_array($context)) {
            $context = [];
        }

        if (! $this->authorization->allowsForContext(
            (string) $account->tenant_id,
            (int) $user->getAuthIdentifier(),
            $permission,
            $context,
        )) {
            abort(403, 'Permission denied.');
        }

        return $next($request);
    }
}
