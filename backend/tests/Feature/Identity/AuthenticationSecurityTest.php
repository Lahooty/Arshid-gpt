<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_account_or_logout_endpoints(): void
    {
        $this->getJson('/api/v1/account')->assertUnauthorized();
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_login_rejects_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'login-security@example.test',
            'password' => Hash::make('correct-password'),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'login-security@example.test',
            'password' => 'incorrect-password',
        ])->assertUnprocessable();
    }

    public function test_valid_login_creates_an_authenticated_session_for_account_routes(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Login Owner',
            'login-session@example.test',
            'correct-password',
            SiteCountryCode::AZ,
        );

        $this->postJson('/api/v1/auth/login', [
            'email' => 'login-session@example.test',
            'password' => 'correct-password',
        ])->assertOk()->assertJsonPath('user.id', $owner->id);

        $this->getJson('/api/v1/account')->assertOk();
    }

    public function test_suspended_identity_cannot_establish_an_authenticated_session(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Suspended Owner',
            'suspended-login@example.test',
            'correct-password',
            SiteCountryCode::AZ,
        );
        $owner->forceFill(['status' => 'suspended'])->save();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'suspended-login@example.test',
            'password' => 'correct-password',
        ])->assertUnprocessable();

        $this->getJson('/api/v1/account')->assertUnauthorized();
    }

    public function test_login_is_independent_of_legacy_membership_state(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Active Installation Owner',
            'membership-independent@example.test',
            'correct-password',
            SiteCountryCode::AZ,
        );

        $this->postJson('/api/v1/auth/login', [
            'email' => 'membership-independent@example.test',
            'password' => 'correct-password',
        ])->assertOk()->assertJsonPath('user.id', $owner->id);
    }

    public function test_logout_clears_authenticated_session(): void
    {
        $user = app(BootstrapOwner::class)->execute(
            'Logout Owner',
            'logout-session@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->actingAs($user)->getJson('/api/v1/account')->assertOk();
        $this->actingAs($user)->postJson('/api/v1/auth/logout')->assertOk();
        $this->getJson('/api/v1/account')->assertUnauthorized();
    }
    public function test_login_and_logout_work_without_an_account_or_tenant_membership(): void
    {
        $user = User::factory()->create([
            'email' => 'standalone-login@example.test',
            'password' => Hash::make('correct-password'),
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'standalone-login@example.test',
            'password' => 'correct-password',
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $login = DB::table('identity_activity_logs')
            ->where('event_key', 'identity.auth.login.succeeded')
            ->where('actor_user_id', $user->id)
            ->first();

        $this->assertNotNull($login);
        self::assertFalse(Schema::hasColumn('identity_activity_logs', 'tenant_id'));

        $this->postJson('/api/v1/auth/logout')->assertOk();

        $logout = DB::table('identity_activity_logs')
            ->where('event_key', 'identity.auth.logout')
            ->where('actor_user_id', $user->id)
            ->first();

        $this->assertNotNull($logout);
        self::assertFalse(Schema::hasColumn('identity_activity_logs', 'tenant_id'));
    }

}
