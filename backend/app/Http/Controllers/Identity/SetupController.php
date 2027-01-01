<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Site\SiteIdentityRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteIdentity;
use Modules\Settings\Domain\Site\SiteType;

final class SetupController extends Controller
{
    public function status(Request $request): JsonResponse|View
    {
        $installed = DB::table('identity_site_owner')->where('site_key', 'primary')->exists();

        if (! $request->expectsJson()) {
            return view('setup', ['installed' => $installed]);
        }

        return response()->json([
            'data' => [
                'setup_required' => ! $installed,
                'installed' => $installed,
            ],
        ]);
    }

    public function store(
        Request $request,
        BootstrapOwner $bootstrapOwner,
        SelectSiteType $selectSiteType,
        SiteIdentityRepository $siteIdentity,
    ): JsonResponse {
        abort_if(
            DB::table('identity_site_owner')->where('site_key', 'primary')->exists(),
            409,
            'This installation has already been configured.',
        );

        abort_if(
            DB::table('users')->exists(),
            409,
            'User records already exist without an installation Owner. Resolve the existing identity data before running setup.',
        );

        $validated = $request->validate([
            'owner_name' => ['required', 'string', 'min:2', 'max:160'],
            'owner_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'owner_username' => ['nullable', 'string', 'min:3', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('users', 'username')],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'country_code' => ['required', Rule::enum(SiteCountryCode::class)],
            'site_type' => ['required', Rule::enum(SiteType::class)],
            'site_name' => ['required', 'string', 'min:2', 'max:160'],
            'site_title' => ['nullable', 'string', 'min:2', 'max:180'],
        ]);

        $owner = DB::transaction(function () use ($validated, $bootstrapOwner, $selectSiteType, $siteIdentity): User {
            abort_if(
                DB::table('identity_site_owner')->where('site_key', 'primary')->lockForUpdate()->exists(),
                409,
                'This installation has already been configured.',
            );

            $owner = $bootstrapOwner->execute(
                name: $validated['owner_name'],
                email: $validated['owner_email'],
                password: $validated['password'],
                countryCode: SiteCountryCode::from($validated['country_code']),
                username: $validated['owner_username'] ?? null,
            );

            $selectSiteType->execute('primary', SiteType::from($validated['site_type']));
            $siteIdentity->save(new SiteIdentity(
                name: $validated['site_name'],
                title: $validated['site_title'] ?? $validated['site_name'],
                contactEmail: $validated['owner_email'],
            ));

            return $owner;
        });

        Auth::login($owner);
        $request->session()->regenerate();

        return response()->json([
            'data' => [
                'installed' => true,
                'owner' => [
                    'id' => (int) $owner->id,
                    'username' => (string) $owner->username,
                    'name' => (string) $owner->name,
                    'email' => (string) $owner->email,
                ],
                'site' => [
                    'type' => $validated['site_type'],
                    'name' => $validated['site_name'],
                    'title' => $validated['site_title'] ?? $validated['site_name'],
                ],
            ],
        ], 201);
    }
}
