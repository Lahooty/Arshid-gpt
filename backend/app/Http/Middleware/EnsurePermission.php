<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Symfony\Component\HttpFoundation\Response;

final class EnsurePermission
{
    public function __construct(
        private AuthorizationService $authorization,
        private CurrentAccount $accounts,
    ) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        $account = $this->accounts->forUser((int) $user->getAuthIdentifier());

        if ($account === null) {
            abort(403, 'Account access denied.');
        }

        // Only server-side middleware/controllers may populate this attribute after loading the
        // target resource. Never build authorization context from raw request input here.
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
