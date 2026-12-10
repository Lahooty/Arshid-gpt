<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class AuthenticationService
{
    /**
     * @param array{email: string, password: string} $credentials
     */
    public function authenticate(array $credentials, ?string $ipAddress = null, ?string $userAgent = null): User
    {
        if (! Auth::attempt($credentials)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are invalid.'],
            ]);
        }

        $user = Auth::user();

        if (! $user instanceof User || $user->status !== 'active') {
            Auth::logout();

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are invalid.'],
            ]);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $this->writeActivity(
            (int) $user->getAuthIdentifier(),
            'identity.auth.login.succeeded',
            $ipAddress,
            $userAgent,
        );

        return $user;
    }

    public function recordLogout(?User $user, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        if ($user === null) {
            return;
        }

        $this->writeActivity(
            (int) $user->getAuthIdentifier(),
            'identity.auth.logout',
            $ipAddress,
            $userAgent,
        );
    }

    private function writeActivity(
        int $userId,
        string $eventKey,
        ?string $ipAddress,
        ?string $userAgent,
    ): void {
        if (! Schema::hasTable('identity_activity_logs')) {
            return;
        }

        DB::table('identity_activity_logs')->insert([
            'tenant_id' => null,
            'actor_user_id' => $userId,
            'target_user_id' => $userId,
            'event_key' => $eventKey,
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
            'created_at' => now(),
        ]);
    }
}
