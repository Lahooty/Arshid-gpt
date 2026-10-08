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
    public function __construct(
        private readonly CurrentAccount $currentAccount,
        private readonly SiteDomainRepository $repository,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $tenantId = $this->currentAccount->resolve($request->user())->tenant_id;

        return response()->json([
            'domain' => $this->repository->get($tenantId)->toArray(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hostname' => ['sometimes', 'required', 'string', 'max:253'],
            'is_primary' => ['sometimes', 'boolean'],
            'https_only' => ['sometimes', 'boolean'],
            'verification_method' => ['sometimes', 'nullable', 'in:dns,file,meta'],
            'verification_token' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $tenantId = $this->currentAccount->resolve($request->user())->tenant_id;
        $current = $this->repository->get($tenantId)->toArray();

        $this->repository->save($tenantId, new SiteDomain(
            hostname: $validated['hostname'] ?? $current['hostname'],
            isPrimary: $validated['is_primary'] ?? $current['is_primary'],
            httpsOnly: $validated['https_only'] ?? $current['https_only'],
            verificationMethod: array_key_exists('verification_method', $validated)
                ? $validated['verification_method']
                : $current['verification_method'],
            verificationToken: array_key_exists('verification_token', $validated)
                ? $validated['verification_token']
                : $current['verification_token'],
        ));

        return $this->show($request);
    }
}
