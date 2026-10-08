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

        if (! $this->authorization->allows(
            (string) $account->tenant_id,
            (int) $user->getAuthIdentifier(),
            $permission,
        )) {
            abort(403, 'Permission denied.');
        }

        return $next($request);
    }
}
