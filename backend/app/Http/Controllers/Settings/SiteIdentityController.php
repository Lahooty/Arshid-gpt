<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SiteIdentityRepository;

final class SiteIdentityController extends Controller
{
    public function show(Request $request, CurrentAccount $accounts, SiteIdentityRepository $identities): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(
            $identities->get()->toArray(),
        );
    }

    public function update(Request $request, CurrentAccount $accounts, SiteIdentityRepository $identities): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());

        abort_if($account === null, 403, 'Account access denied.');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'title' => ['sometimes', 'string', 'max:255'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'logo_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'favicon_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', 'string', 'in:active,maintenance'],
            'maintenance_message' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $identity = $identities->update($validated);

        return response()->json($identity->toArray());
    }
}
