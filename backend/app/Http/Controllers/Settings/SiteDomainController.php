<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SiteDomainRepository;
use Modules\Settings\Domain\Site\SiteDomain;

final class SiteDomainController extends Controller
{
    public function show(Request $request, CurrentAccount $accounts, SiteDomainRepository $repository): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        $domain = $repository->get()->toArray();
        $verificationTokenConfigured = is_string($domain['verification_token'] ?? null)
            && $domain['verification_token'] !== '';
        unset($domain['verification_token']);

        return response()->json([
            'domain' => [
                ...$domain,
                'verification_token_configured' => $verificationTokenConfigured,
            ],
        ]);
    }

    public function update(Request $request, CurrentAccount $accounts, SiteDomainRepository $repository): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        $validated = $request->validate([
            'hostname' => ['sometimes', 'required', 'string', 'max:253'],
            'is_primary' => ['sometimes', 'boolean'],
            'https_only' => ['sometimes', 'boolean'],
            'verification_method' => ['sometimes', 'nullable', 'in:dns,file,meta'],
        ]);

        $current = $repository->get()->toArray();

        $repository->save(new SiteDomain(
            hostname: $validated['hostname'] ?? $current['hostname'],
            isPrimary: $validated['is_primary'] ?? $current['is_primary'],
            httpsOnly: $validated['https_only'] ?? $current['https_only'],
            verificationMethod: array_key_exists('verification_method', $validated)
                ? $validated['verification_method']
                : $current['verification_method'],
            verificationToken: $current['verification_token'],
        ));

        return $this->show($request, $accounts, $repository);
    }
}
