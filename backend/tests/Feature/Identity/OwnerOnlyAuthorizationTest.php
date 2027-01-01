<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class OwnerOnlyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_only_permission_ignores_role_and_admin_wildcard_grants_but_accepts_owner_delegation(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'owner-only@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $userId = DB::table('users')->insertGetId([
            'name' => 'Admin',
            'email' => 'owner-only-admin@example.test',
            'password' => 'hashed',
            'status' => 'active',
        ]);

        $permissionId = DB::table('identity_permissions')->where('key', 'settings.site.type.change')->value('id');
        self::assertNotNull($permissionId);

        $roleId = DB::table('identity_roles')->insertGetId([
            'name' => 'All Permissions Admin',
            'code' => 'all_permissions_admin',
            'role_class' => 'admin',
            'level' => 900,
            'is_system' => false,
            'grants_all_permissions' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupId = DB::table('identity_groups')->insertGetId([
            'name' => 'Admins',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_group_roles')->insert([
            'group_id' => $groupId,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_user_groups')->insert([
            'user_id' => $userId,
            'group_id' => $groupId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorization = new AuthorizationService(
            new EloquentPermissionAssignmentRepository,
            new PermissionReducer,
        );

        self::assertTrue($authorization->allows((int) $owner->id, 'settings.site.type.change'));
        self::assertFalse($authorization->allows($userId, 'settings.site.type.change'));

        DB::table('identity_user_permission_overrides')->insert([
            'user_id' => $userId,
            'permission_id' => $permissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::assertTrue($authorization->allows($userId, 'settings.site.type.change'));
    }

    public function test_owner_only_delegation_status_is_visible_only_to_owner_or_target_member(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'owner-only-read-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $memberA = User::factory()->create(['name' => 'Member A']);
        $memberB = User::factory()->create(['name' => 'Member B']);

        $endpointForB = '/api/v1/identity/permissions/owner-only/'.$memberB->id;
        $this->actingAs($memberA)->getJson($endpointForB)->assertForbidden();
        $this->actingAs($memberA)->getJson('/api/v1/identity/permissions/owner-only/'.$memberA->id)
            ->assertOk()->assertJsonPath('can_manage', false);
        $this->actingAs($owner)->getJson($endpointForB)
            ->assertOk()->assertJsonPath('can_manage', true);
    }

    public function test_only_owner_can_manage_owner_only_permission_delegation_via_api(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'owner-only-api@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create(['name' => 'Delegated Site Manager']);

        $endpoint = '/api/v1/identity/permissions/owner-only/'.$member->id;
        $this->actingAs($member)->putJson($endpoint, ['enabled' => true])->assertForbidden();

        $this->actingAs($owner)->putJson($endpoint, [
            'enabled' => true,
            'reason' => 'Delegated site-type migration approval',
        ])->assertOk();
        $permissionId = DB::table('identity_permissions')->where('key', 'settings.site.type.change')->value('id');
        $this->assertDatabaseHas('identity_user_permission_overrides', [
            'user_id' => $member->id,
            'permission_id' => $permissionId,
            'effect' => 'allow',
        ]);
        $this->assertDatabaseHas('identity_authority_audit_events', [
            'actor_user_id' => $owner->id,
            'subject_user_id' => $member->id,
            'event_key' => 'owner_permission.delegated',
        ]);
        $grantAuditCount = DB::table('identity_authority_audit_events')
            ->where('event_key', 'owner_permission.delegated')
            ->count();
        $grantDetails = json_decode((string) DB::table('identity_authority_audit_events')
            ->where('event_key', 'owner_permission.delegated')
            ->value('details'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('settings.site.type.change', $grantDetails['permission']);
        self::assertSame('Delegated site-type migration approval', $grantDetails['reason']);

        // Repeating the same state is idempotent and must not create a false audit event.
        $this->actingAs($owner)->putJson($endpoint, ['enabled' => true])->assertOk();
        self::assertSame($grantAuditCount, DB::table('identity_authority_audit_events')
            ->where('event_key', 'owner_permission.delegated')
            ->count());

        $this->actingAs($owner)->putJson($endpoint, [
            'enabled' => false,
            'reason' => 'Delegation ended',
        ])->assertOk();
        $this->assertDatabaseMissing('identity_user_permission_overrides', [
            'user_id' => $member->id,
            'permission_id' => $permissionId,
        ]);
        $this->assertDatabaseHas('identity_authority_audit_events', [
            'actor_user_id' => $owner->id,
            'subject_user_id' => $member->id,
            'event_key' => 'owner_permission.revoked',
        ]);
        $revokeDetails = json_decode((string) DB::table('identity_authority_audit_events')
            ->where('event_key', 'owner_permission.revoked')
            ->value('details'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Delegation ended', $revokeDetails['reason']);
    }
}
