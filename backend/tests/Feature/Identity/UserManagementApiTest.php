<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Domain\Person\PersonIdentityKey;
use Modules\Identity\Domain\Person\PersonIdentityType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class UserManagementApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_owner_persists_person_and_encrypted_unverified_email_identity(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Person Owner', 'person-owner@example.test', 'password', SiteCountryCode::AZ);
        $personId = (string) $owner->getAttribute('person_id');
        self::assertNotNull($owner->fresh()->password_changed_at);

        $this->assertDatabaseHas('persons', ['id' => $personId, 'country_code' => 'AZ']);
        $identity = DB::table('person_login_identities')->where('person_id', $personId)->where('identity_type', 'email')->first();

        self::assertNotNull($identity);
        self::assertSame('unverified', $identity->status);
        self::assertSame(PersonIdentityKey::from(PersonIdentityType::EMAIL, 'person-owner@example.test')->value, $identity->identity_key);
        self::assertSame('person-owner@example.test', Crypt::decryptString((string) $identity->identifier_ciphertext));
        self::assertDatabaseHas('person_identity_audits', [
            'person_id' => $personId,
            'subject_id' => $identity->id,
            'action' => 'identity_created',
        ]);
    }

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

    public function test_invitation_acceptance_registers_member_verifies_email_and_establishes_session(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Acceptance Owner', 'acceptance-owner@example.test', 'password', SiteCountryCode::AZ);
        $invitation = $this->actingAs($owner)->postJson('/api/v1/identity/invitations', [
            'email' => 'accepted-member@example.test',
        ])->assertCreated();
        $token = (string) $invitation->json('token');
        $invitationId = (int) $invitation->json('invitation.id');

        auth()->logout();
        $response = $this->postJson('/api/v1/identity/invitations/accept', [
            'token' => $token,
            'name' => 'Accepted Member',
            'password' => 'MemberPass9!',
            'password_confirmation' => 'MemberPass9!',
        ])->assertOk()->assertJsonPath('status', 'accepted')
            ->assertJsonPath('user.email', 'accepted-member@example.test');

        $memberId = (int) $response->json('user.id');
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $this->assertDatabaseHas('identity_invitations', [
            'id' => $invitationId,
            'status' => 'accepted',
        ]);
        $this->assertDatabaseHas('identity_memberships', [
            'tenant_id' => $tenantId,
            'user_id' => $memberId,
            'status' => 'active',
        ]);
        $personId = (string) DB::table('users')->where('id', $memberId)->value('person_id');
        $this->assertDatabaseHas('persons', ['id' => $personId, 'country_code' => 'AZ']);
        $emailIdentity = DB::table('person_login_identities')->where('person_id', $personId)->where('identity_type', 'email')->first();
        self::assertNotNull($emailIdentity);
        self::assertSame('verified', $emailIdentity->status);
        self::assertSame('accepted-member@example.test', Crypt::decryptString((string) $emailIdentity->identifier_ciphertext));
        $this->assertDatabaseHas('person_identity_audits', [
            'person_id' => $personId,
            'subject_id' => $emailIdentity->id,
            'action' => 'identity_verified',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $memberId,
            'email_verified_at' => now()->toDateTimeString(),
            'group_code' => '1300',
        ]);
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $memberId,
            'target_user_id' => $memberId,
            'event_key' => 'identity.invitation.accepted',
        ]);
        $this->getJson('/api/v1/account')->assertOk();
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

    public function test_member_profile_is_tenant_scoped_and_exposes_username_but_never_sid_or_credentials(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Profile Owner', 'profile-owner@example.test', 'StrongPass9!', SiteCountryCode::AZ);
        $member = User::factory()->create([
            'name' => 'Profile Member',
            'email' => 'profile-member@example.test',
            'username' => 'profilemember',
            'sid' => 'PRIVATE-SID-DO-NOT-RETURN',
        ]);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)->getJson('/api/v1/identity/users/by-username/'.$member->username)->assertOk()
            ->assertJsonPath('user.username', 'profilemember')
            ->assertJsonPath('user.name', 'Profile Member')
            ->assertJsonPath('user.email', 'profile-member@example.test')
            ->assertJsonPath('user.membership_status', 'active');

        $this->assertStringNotContainsString('sid', strtolower($response->getContent()));
        $this->assertStringNotContainsString('password_hash', strtolower($response->getContent()));
        $this->assertStringNotContainsString('"password":', strtolower($response->getContent()));
        $this->assertStringNotContainsString('PRIVATE-SID-DO-NOT-RETURN', $response->getContent());

        $this->assertDatabaseHas('identity_memberships', ['id' => $membershipId, 'tenant_id' => $tenantId]);
        $this->actingAs($owner)->getJson('/api/v1/identity/users/by-username/unknownmember')->assertNotFound();
    }

    public function test_member_profile_returns_masked_phone_and_national_id_and_profile_details(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Profile Details Owner', 'profile-details-owner@example.test', 'StrongPass9!', SiteCountryCode::AZ);
        $member = User::factory()->create([
            'name' => 'Profile Details Member',
            'email' => 'profile-details-member@example.test',
            'username' => 'profiledetails',
        ]);
        $personId = (string) \Illuminate\Support\Str::uuid();
        DB::table('persons')->insert([
            'id' => $personId,
            'country_code' => 'IR',
            'date_of_birth' => '1990-04-12',
            'gender' => 'female',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('users')->where('id', $member->id)->update(['person_id' => $personId]);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('person_login_identities')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'person_id' => $personId,
            'identity_type' => 'phone',
            'provider' => null,
            'identity_key' => hash('sha256', 'profile-details-phone'),
            'identifier_ciphertext' => Crypt::encryptString('+989121234567'),
            'country_code' => 'IR',
            'status' => 'verified',
            'verified_at' => now(),
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('person_identity_documents')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'person_id' => $personId,
            'document_type' => 'national_id',
            'country_code' => 'IR',
            'document_key' => hash('sha256', 'profile-details-national-id'),
            'document_number_ciphertext' => Crypt::encryptString('1234567890'),
            'status' => 'verified',
            'verified_at' => now(),
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)
            ->getJson('/api/v1/identity/users/by-username/'.$member->username)
            ->assertOk()
            ->assertJsonPath('user.sensitive_data_access', true)
            ->assertJsonPath('user.phone', '+989•••••4567')
            ->assertJsonPath('user.phone_verified', true)
            ->assertJsonPath('user.date_of_birth', '1990-04-12')
            ->assertJsonPath('user.gender', 'female')
            ->assertJsonPath('user.national_id_masked', '12••••••90')
            ->assertJsonPath('user.national_id_status', 'verified');

        $this->assertStringNotContainsString('+989121234567', $response->getContent());
        $this->assertStringNotContainsString('1234567890', $response->getContent());
        $this->assertStringNotContainsString($personId, $response->getContent());
    }

    public function test_member_profile_hides_personal_fields_without_sensitive_permission(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Restricted Profile Owner', 'restricted-profile-owner@example.test', 'StrongPass9!', SiteCountryCode::AZ);
        $member = User::factory()->create([
            'name' => 'Restricted Profile Member',
            'email' => 'restricted-profile-member@example.test',
            'username' => 'restrictedprofile',
        ]);
        $viewer = User::factory()->create([
            'name' => 'Profile Reader',
            'email' => 'profile-reader@example.test',
            'username' => 'profilereader',
        ]);
        $personId = (string) \Illuminate\Support\Str::uuid();
        DB::table('persons')->insert([
            'id' => $personId, 'country_code' => 'IR', 'date_of_birth' => '1990-04-12',
            'gender' => 'female', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('users')->where('id', $member->id)->update(['person_id' => $personId]);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $viewer->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $role = $this->actingAs($owner)->postJson('/api/v1/identity/roles', [
            'name' => 'Profile Reader Role',
            'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow']],
        ])->assertCreated()->json();
        $group = $this->actingAs($owner)->postJson('/api/v1/identity/groups', [
            'name' => 'Profile Readers', 'role_ids' => [$role['id']],
        ])->assertCreated()->json();
        $this->actingAs($owner)->postJson('/api/v1/identity/groups/'.$group['id'].'/members', [
            'user_id' => $viewer->id,
        ])->assertOk();

        $this->actingAs($viewer)
            ->getJson('/api/v1/identity/users/by-username/'.$member->username)
            ->assertOk()
            ->assertJsonPath('user.sensitive_data_access', false)
            ->assertJsonPath('user.phone', null)
            ->assertJsonPath('user.date_of_birth', null)
            ->assertJsonPath('user.gender', null)
            ->assertJsonPath('user.national_id_masked', null);
    }

    public function test_member_profile_password_security_thresholds_are_45_46_95_and_96_days(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-10 12:00:00');
        try {
            $owner = app(BootstrapOwner::class)->execute('Password Age Owner', 'password-age-owner@example.test', 'StrongPass9!', SiteCountryCode::AZ);
            $member = User::factory()->create([
                'name' => 'Password Age Member',
                'email' => 'password-age-member@example.test',
                'username' => 'passwordage',
            ]);
            $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);

            foreach ([45 => 'green', 46 => 'yellow', 95 => 'yellow', 96 => 'red'] as $days => $expected) {
                DB::table('users')->where('id', $member->id)->update([
                    'password_changed_at' => now()->subDays($days),
                ]);
                $this->actingAs($owner)
                    ->getJson('/api/v1/identity/users/by-username/'.$member->username)
                    ->assertOk()
                    ->assertJsonPath('user.password_age_days', $days)
                    ->assertJsonPath('user.password_security_state', $expected);
            }

            DB::table('users')->where('id', $member->id)->update(['password_changed_at' => null]);
            $this->actingAs($owner)
                ->getJson('/api/v1/identity/users/by-username/'.$member->username)
                ->assertOk()
                ->assertJsonPath('user.password_age_days', null)
                ->assertJsonPath('user.password_security_state', 'red');
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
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
        self::assertNotNull($user->fresh()->password_changed_at);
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

    public function test_activity_api_supports_date_range_and_ascending_or_descending_order(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Activity Sort Owner', 'activity-sort-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $olderAt = now()->subDay()->startOfSecond();
        $newerAt = now()->startOfSecond();

        DB::table('identity_activity_logs')->insert([
            [
                'tenant_id' => $tenantId,
                'actor_user_id' => $owner->id,
                'target_user_id' => $owner->id,
                'event_key' => 'test.activity.older',
                'metadata' => json_encode(['source' => 'test'], JSON_THROW_ON_ERROR),
                'created_at' => $olderAt,
            ],
            [
                'tenant_id' => $tenantId,
                'actor_user_id' => $owner->id,
                'target_user_id' => $owner->id,
                'event_key' => 'test.activity.newer',
                'metadata' => json_encode(['source' => 'test'], JSON_THROW_ON_ERROR),
                'created_at' => $newerAt,
            ],
        ]);

        $baseQuery = '/api/v1/identity/activity?per_page=10&from='.$olderAt->toISOString().'&to='.$newerAt->toISOString();
        $this->actingAs($owner)->getJson($baseQuery.'&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.event_key', 'test.activity.older')
            ->assertJsonPath('data.1.event_key', 'test.activity.newer')
            ->assertJsonPath('data.0.actor_user_id', $owner->id)
            ->assertJsonPath('data.0.target_user_id', $owner->id);

        $this->actingAs($owner)->getJson($baseQuery.'&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.event_key', 'test.activity.newer')
            ->assertJsonPath('data.1.event_key', 'test.activity.older');
    }

    public function test_non_owner_cannot_manage_roles_groups_or_invitations(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Management Owner', 'management-owner@example.test', 'password', SiteCountryCode::AZ);
        $member = User::factory()->create(['name' => 'Restricted Member', 'email' => 'restricted-member@example.test']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)->postJson('/api/v1/identity/roles', ['name' => 'Unauthorized Role'])->assertForbidden();
        $this->actingAs($member)->postJson('/api/v1/identity/groups', ['name' => 'Unauthorized Group'])->assertForbidden();
        $this->actingAs($member)->postJson('/api/v1/identity/invitations', ['email' => 'unauthorized@example.test'])->assertForbidden();

        $this->assertDatabaseMissing('identity_roles', ['tenant_id' => $tenantId, 'name' => 'Unauthorized Role']);
        $this->assertDatabaseMissing('identity_groups', ['tenant_id' => $tenantId, 'name' => 'Unauthorized Group']);
        $this->assertDatabaseMissing('identity_invitations', ['tenant_id' => $tenantId, 'email' => 'unauthorized@example.test']);
    }

    public function test_role_management_rejects_owner_only_permission_grants(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Protected Role Owner', 'protected-role-owner@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($owner)->postJson('/api/v1/identity/roles', [
            'name' => 'Invalid Owner Role',
            'permissions' => [['key' => 'settings.site.type.change', 'effect' => 'allow']],
        ])->assertUnprocessable();

        $role = $this->actingAs($owner)->postJson('/api/v1/identity/roles', [
            'name' => 'Ordinary Role',
            'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow']],
        ])->assertCreated()->json();

        $this->actingAs($owner)->patchJson('/api/v1/identity/roles/'.$role['id'], [
            'permissions' => [['key' => 'settings.site.type.change', 'effect' => 'allow']],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('identity_role_permissions', [
            'role_id' => $role['id'],
            'permission_id' => DB::table('identity_permissions')->where('key', 'settings.site.type.change')->value('id'),
        ]);
    }

    public function test_role_and_group_management_reject_cross_account_ids(): void
    {
        $ownerA = app(BootstrapOwner::class)->execute('Group Owner A', 'group-owner-a@example.test', 'password', SiteCountryCode::AZ);
        $ownerB = app(BootstrapOwner::class)->execute('Group Owner B', 'group-owner-b@example.test', 'password', SiteCountryCode::AZ);
        $memberB = User::factory()->create(['name' => 'Foreign Member', 'email' => 'foreign-member@example.test']);
        $tenantB = (string) DB::table('accounts')->where('owner_user_id', $ownerB->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantB,
            'user_id' => $memberB->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $foreignRole = $this->actingAs($ownerB)->postJson('/api/v1/identity/roles', [
            'name' => 'Foreign Role',
            'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow']],
        ])->assertCreated()->json();
        $foreignGroup = $this->actingAs($ownerB)->postJson('/api/v1/identity/groups', [
            'name' => 'Foreign Group',
            'role_ids' => [$foreignRole['id']],
        ])->assertCreated()->json();

        $this->actingAs($ownerA)->postJson('/api/v1/identity/groups', [
            'name' => 'Invalid Cross Account Group',
            'role_ids' => [$foreignRole['id']],
        ])->assertUnprocessable();

        $this->actingAs($ownerA)->postJson('/api/v1/identity/groups/'.$foreignGroup['id'].'/members', [
            'user_id' => $ownerA->id,
        ])->assertNotFound();

        $ownGroup = $this->actingAs($ownerA)->postJson('/api/v1/identity/groups', [
            'name' => 'Local Group',
        ])->assertCreated()->json();

        $this->actingAs($ownerA)->postJson('/api/v1/identity/groups/'.$ownGroup['id'].'/members', [
            'user_id' => $memberB->id,
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('identity_user_groups', [
            'membership_id' => DB::table('identity_memberships')->where('tenant_id', $tenantB)->where('user_id', $memberB->id)->value('id'),
            'group_id' => $ownGroup['id'],
        ]);
    }

    public function test_owner_can_suspend_and_restore_a_member_with_audit_history(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Lifecycle Owner', 'lifecycle-owner@example.test', 'password', SiteCountryCode::AZ);
        $member = User::factory()->create(['name' => 'Lifecycle Member', 'email' => 'lifecycle-member@example.test']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id.'/status', [
            'status' => 'suspended',
        ])->assertOk()->assertJsonPath('member.identity_status', 'suspended')
            ->assertJsonPath('member.membership_status', 'suspended');

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'suspended']);
        $this->assertDatabaseHas('identity_memberships', ['tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'suspended']);
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId, 'actor_user_id' => $owner->id, 'target_user_id' => $member->id,
            'event_key' => 'identity.member.suspended',
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id.'/status', [
            'status' => 'active',
        ])->assertOk()->assertJsonPath('member.identity_status', 'active')
            ->assertJsonPath('member.membership_status', 'active');

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'active']);
        $this->assertDatabaseHas('identity_memberships', ['tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active']);
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId, 'actor_user_id' => $owner->id, 'target_user_id' => $member->id,
            'event_key' => 'identity.member.restored',
        ]);
    }

    public function test_member_lifecycle_endpoint_cannot_suspend_the_account_owner(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Protected Lifecycle Owner', 'protected-lifecycle-owner@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$owner->id.'/status', [
            'status' => 'suspended',
        ])->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'status' => 'active']);
    }

    public function test_owner_can_edit_member_profile_with_audited_field_changes(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Profile Editor Owner', 'profile-editor-owner@example.test', 'password', SiteCountryCode::AZ);
        $member = User::factory()->create(['name' => 'Before Edit', 'email' => 'profile-edit-member@example.test']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id, [
            'name' => 'After Edit',
        ])->assertOk()
            ->assertJsonPath('member.id', $member->id)
            ->assertJsonPath('member.name', 'After Edit')
            ->assertJsonPath('member.changed_fields', ['name']);

        $this->assertDatabaseHas('users', ['id' => $member->id, 'name' => 'After Edit']);
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $owner->id,
            'target_user_id' => $member->id,
            'event_key' => 'identity.member.profile_updated',
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$owner->id, [
            'name' => 'Attempted Owner Change',
        ])->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $owner->id, 'name' => 'Profile Editor Owner']);
    }

    public function test_avatar_picker_is_scoped_to_actor_and_target_and_notifies_asset_owner_and_target(): void
    {
        Storage::fake('media_private');
        $owner = app(BootstrapOwner::class)->execute('Avatar Manager', 'avatar-manager@example.test', 'password', SiteCountryCode::AZ);
        $member = User::factory()->create(['name' => 'Avatar Target', 'email' => 'avatar-target@example.test']);
        $other = User::factory()->create(['name' => 'Unrelated Member', 'email' => 'avatar-unrelated@example.test']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        foreach ([$member, $other] as $user) {
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $managerAsset = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('manager-avatar.png', 128, 128)->mimeType('image/png'),
        ])->assertCreated()->json('asset.id');

        $targetAsset = $this->actingAs($member)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('target-avatar.png', 128, 128)->mimeType('image/png'),
        ])->assertCreated()->json('asset.id');

        $unrelatedAsset = $this->actingAs($other)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('unrelated-avatar.png', 128, 128)->mimeType('image/png'),
        ])->assertCreated()->json('asset.id');

        $options = $this->actingAs($owner)
            ->getJson('/api/v1/identity/users/'.$member->id.'/avatar-options')
            ->assertOk()
            ->assertJsonPath('assets.total', 2);

        /** @var array<int, array{id: int|string}> $assetRows */
        $assetRows = $options->json('assets.data');
        $visibleAssetIds = array_map(static fn (array $asset): int => (int) $asset['id'], $assetRows);
        self::assertContains((int) $managerAsset, $visibleAssetIds);
        self::assertContains((int) $targetAsset, $visibleAssetIds);
        self::assertNotContains((int) $unrelatedAsset, $visibleAssetIds);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id, [
            'name' => 'Avatar Target',
            'avatar_asset_id' => (int) $unrelatedAsset,
        ])->assertUnprocessable();

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id, [
            'name' => 'Avatar Target',
            'avatar_asset_id' => (int) $managerAsset,
        ])->assertOk()
            ->assertJsonPath('member.avatar.id', (int) $managerAsset);

        $this->assertDatabaseHas('users', ['id' => $member->id, 'avatar_asset_id' => (int) $managerAsset]);
        $this->assertDatabaseHas('user_media_assets', [
            'id' => (int) $managerAsset,
            'owner_user_id' => (int) $owner->id,
        ]);
        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => (int) $owner->id,
            'target_user_id' => (int) $member->id,
            'event_key' => 'identity.member.avatar_assigned',
        ]);

        foreach ([(int) $owner->id, (int) $member->id] as $recipientId) {
            $notification = DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $recipientId)
                ->where('type', 'identity.member.avatar_used')
                ->first();

            self::assertNotNull($notification);
            $payload = json_decode((string) $notification->data, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame((int) $owner->id, $payload['asset_owner_user_id']);
            self::assertSame((int) $owner->id, $payload['operation_actor_user_id']);
            self::assertSame((int) $member->id, $payload['target_user_id']);
            self::assertSame((int) $managerAsset, $payload['asset_id']);
        }

        $this->actingAs($owner)->get('/api/v1/identity/users/'.$member->id.'/avatar')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp');
    }

    public function test_admin_member_profile_update_rejects_invalid_name_and_non_members(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Profile Validation Owner', 'profile-validation-owner@example.test', 'password', SiteCountryCode::AZ);
        $foreign = User::factory()->create(['name' => 'Foreign Profile', 'email' => 'foreign-profile@example.test']);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$foreign->id, [
            'name' => '',
        ])->assertUnprocessable();

        $this->patchJson('/api/v1/identity/users/'.$foreign->id, [
            'name' => 'Should Not Update',
        ])->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $foreign->id, 'name' => 'Foreign Profile']);
    }
}
