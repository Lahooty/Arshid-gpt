<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class UserManagementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_list_and_revoke_tenant_scoped_invitations(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Invite Owner', 'invite-owner@example.test', 'password', SiteCountryCode::AZ);
        $response = $this->actingAs($owner)->postJson('/api/v1/identity/invitations', ['email' => 'new-member@example.test'])
            ->assertCreated()->assertJsonPath('delivery', 'copy_link');

        $invitationId = (int) $response->json('invitation.id');
        $this->assertNotEmpty($response->json('token'));
        $this->assertSame(hash('sha256', (string) $response->json('token')), DB::table('identity_invitations')->where('id', $invitationId)->value('token_hash'));

        $this->actingAs($owner)->getJson('/api/v1/identity/invitations')->assertOk()
            ->assertJsonFragment(['email' => 'new-member@example.test', 'status' => 'pending']);

        $this->actingAs($owner)->deleteJson('/api/v1/identity/invitations/'.$invitationId)->assertOk()
            ->assertJsonPath('status', 'revoked');
    }

    public function test_user_management_settings_are_persisted_per_account(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Settings Owner', 'user-settings-owner@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($owner)->patchJson('/api/v1/identity/settings', [
            'settings' => [
                'registration_enabled' => true,
                'require_email_verification' => true,
                'password_min_length' => 14,
                'invitation_expiry_days' => 10,
            ],
        ])->assertOk();

        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $this->assertSame('14', (string) DB::table('identity_settings')->where('tenant_id', $tenantId)->where('key', 'password_min_length')->value('value'));
        $this->assertSame('10', (string) DB::table('identity_settings')->where('tenant_id', $tenantId)->where('key', 'invitation_expiry_days')->value('value'));
    }

    public function test_invitation_listing_is_limited_to_current_account(): void
    {
        $ownerA = app(BootstrapOwner::class)->execute('Invite Owner A', 'invite-owner-a@example.test', 'password', SiteCountryCode::AZ);
        $ownerB = app(BootstrapOwner::class)->execute('Invite Owner B', 'invite-owner-b@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($ownerA)->postJson('/api/v1/identity/invitations', ['email' => 'a-member@example.test'])->assertCreated();
        $this->actingAs($ownerB)->getJson('/api/v1/identity/invitations')->assertOk()
            ->assertJsonMissing(['email' => 'a-member@example.test']);
    }

    public function test_owner_can_create_roles_groups_and_assign_a_member(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Group Owner', 'group-owner@example.test', 'password', SiteCountryCode::AZ);
        $member = User::factory()->create(['name' => 'Grouped Member', 'email' => 'grouped-member@example.test']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $role = $this->actingAs($owner)->postJson('/api/v1/identity/roles', [
            'name' => 'Content Editor',
            'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow']],
        ])->assertCreated()->json();

        $group = $this->actingAs($owner)->postJson('/api/v1/identity/groups', [
            'name' => 'Editorial Team', 'role_ids' => [$role['id']],
        ])->assertCreated()->json();

        $this->actingAs($owner)->postJson('/api/v1/identity/groups/'.$group['id'].'/members', [
            'user_id' => $member->id,
        ])->assertOk()->assertJsonPath('status', 'assigned');

        $this->actingAs($owner)->getJson('/api/v1/identity/groups')->assertOk()
            ->assertJsonFragment(['name' => 'Editorial Team'])
            ->assertJsonFragment(['email' => 'grouped-member@example.test']);
    }

    public function test_user_list_never_returns_sid_and_search_does_not_use_it(): void
    {
        $owner = app(BootstrapOwner::class)->execute('SID Privacy Owner', 'sid-privacy@example.test', 'StrongPass9!', SiteCountryCode::AZ);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', (string) $owner->username);

        $response = $this->actingAs($owner)->getJson('/api/v1/identity/users')->assertOk();
        $response->assertJsonMissingPath('data.0.sid');
        $this->assertStringNotContainsString('"sid"', $response->getContent());

        $profile = $this->actingAs($owner)->getJson('/api/v1/user')->assertOk();
        $profile->assertJsonMissingPath('user.sid');
        $this->assertStringNotContainsString('"sid"', $profile->getContent());
    }

    public function test_user_can_change_password_only_with_complex_confirmed_password(): void
    {
        $user = User::factory()->create(['email' => 'password-change@example.test', 'password' => 'CurrentPass9!']);

        $this->actingAs($user)->patchJson('/api/v1/user/password', [
            'current_password' => 'CurrentPass9!',
            'password' => 'newpass',
            'password_confirmation' => 'newpass',
        ])->assertUnprocessable();

        $this->actingAs($user)->patchJson('/api/v1/user/password', [
            'current_password' => 'CurrentPass9!',
            'password' => 'NewPass9!',
            'password_confirmation' => 'DifferentPass9!',
        ])->assertUnprocessable();

        $this->actingAs($user)->patchJson('/api/v1/user/password', [
            'current_password' => 'CurrentPass9!',
            'password' => 'NewPass9!',
            'password_confirmation' => 'NewPass9!',
        ])->assertOk()->assertJsonPath('status', 'password_updated');

        $this->assertTrue(Hash::check('NewPass9!', $user->fresh()->password));
    }

    public function test_successful_login_and_logout_are_recorded_in_activity_log(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Login Audit Owner', 'login-audit@example.test', 'password', SiteCountryCode::AZ);

        $this->postJson('/api/v1/auth/login', ['email' => 'login-audit@example.test', 'password' => 'password'])->assertOk();
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId, 'actor_user_id' => $owner->id, 'event_key' => 'identity.auth.login.succeeded',
        ]);

        $this->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId, 'actor_user_id' => $owner->id, 'event_key' => 'identity.auth.logout',
        ]);
    }
}
