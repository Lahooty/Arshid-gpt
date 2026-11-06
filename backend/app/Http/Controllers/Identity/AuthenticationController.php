<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Application\Account\CurrentAccount;

final class AuthenticationController extends Controller
{
    public function login(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are invalid.'],
            ]);
        }

        $user = Auth::user();
        $account = $user === null ? null : $accounts->forUser((int) $user->getAuthIdentifier());

        // Credentials alone do not grant access: require an active identity and
        // exactly one active account membership before establishing a session.
        if ($user === null || $user->status !== 'active' || $account === null) {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are invalid.'],
            ]);
        }

        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();

        if (Schema::hasTable('identity_activity_logs')) {
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => (string) $account->tenant_id,
                'actor_user_id' => (int) $user->getAuthIdentifier(),
                'target_user_id' => (int) $user->getAuthIdentifier(),
                'event_key' => 'identity.auth.login.succeeded',
                'metadata' => json_encode([], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        }

        return response()->json(['user' => $user]);
    }

    public function logout(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $user = $request->user();
        $account = $user === null ? null : $accounts->forUser((int) $user->getAuthIdentifier());
        if ($user !== null && $account !== null && Schema::hasTable('identity_activity_logs')) {
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => (string) $account->tenant_id,
                'actor_user_id' => (int) $user->getAuthIdentifier(),
                'target_user_id' => (int) $user->getAuthIdentifier(),
                'event_key' => 'identity.auth.logout',
                'metadata' => json_encode([], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['status' => 'ok']);
    }
}
