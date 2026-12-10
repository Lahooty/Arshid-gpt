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

final class ReplaceMemberRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_replace_members_role_without_changing_group_or_overrides(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Role Owner', 'role-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $member = User::factory()->create(['name' => 'Role Member']);
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $oldRole = $this->role($tenantId, 'Old Editorial Role');
        $newRole = $this->role($tenantId, 'New Editorial Role');
        $oldPermission = DB::table('identity_permissions')->insertGetId(['resource' => 'test', 'action' => 'old-role', 'key' => 'test.role.old', 'created_at' => now(), 'updated_at' => now()]);
        $newPermission = DB::table('identity_permissions')->insertGetId(['resource' => 'test', 'action' => 'new-role', 'key' => 'test.role.new', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('identity_role_permissions')->insert([
            ['role_id' => $oldRole, 'permission_id' => $oldPermission, 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()],
            ['role_id' => $newRole, 'permission_id' => $newPermission, 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $group = DB::table('identity_groups')->insertGetId(['tenant_id' => $tenantId, 'name' => 'Editorial', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('identity_group_roles')->insert(['group_id' => $group, 'role_id' => $oldRole, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('identity_user_groups')->insert(['membership_id' => $membershipId, 'group_id' => $group, 'created_at' => now(), 'updated_at' => now()]);
        $permission = DB::table('identity_permissions')->insertGetId(['resource' => 'test', 'action' => 'override', 'key' => 'test.member.override', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('identity_user_permission_overrides')->insert(['tenant_id' => $tenantId, 'user_id' => $member->id, 'permission_id' => $permission, 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id.'/role', ['role_id' => $newRole])
            ->assertOk()->assertJsonPath('member.role_id', $newRole)->assertJsonPath('member.role_name', 'New Editorial Role');

        self::assertSame($newRole, (int) DB::table('identity_membership_roles')->where('membership_id', $membershipId)->value('role_id'));
        self::assertSame(1, DB::table('identity_user_groups')->where('membership_id', $membershipId)->where('group_id', $group)->count());
        self::assertSame(1, DB::table('identity_user_permission_overrides')->where('tenant_id', $tenantId)->where('user_id', $member->id)->count());
        self::assertSame('identity.member.role_replaced', DB::table('identity_activity_logs')->where('target_user_id', $member->id)->value('event_key'));
        $authorization = new AuthorizationService(
            new EloquentPermissionAssignmentRepository,
            new PermissionReducer,
        );
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'test.role.old'));
        self::assertTrue($authorization->allows($tenantId, (int) $member->id, 'test.role.new'));
        self::assertTrue($authorization->allows($tenantId, (int) $member->id, 'test.member.override'));
    }

    public function test_owner_and_foreign_tenant_roles_are_protected(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Protected Role Owner', 'protected-role-owner@example.test', 'password', SiteCountryCode::AZ);
        $otherOwner = app(BootstrapOwner::class)->execute('Other Role Owner', 'other-role-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $foreignTenant = (string) DB::table('accounts')->where('owner_user_id', $otherOwner->id)->value('tenant_id');
        $role = $this->role($tenantId, 'Safe Member Role');
        $foreignRole = $this->role($foreignTenant, 'Foreign Role');
        $member = User::factory()->create();
        DB::table('identity_memberships')->insert(['tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$owner->id.'/role', ['role_id' => $role])->assertForbidden();
        $super = User::factory()->create(['name' => 'Protected Super Admin']);
        DB::table('identity_memberships')->insert(['tenant_id' => $tenantId, 'user_id' => $super->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('identity_super_admins')->insert([
            'tenant_id' => $tenantId, 'user_id' => $super->id, 'previous_group_code' => null,
            'assigned_by_user_id' => $owner->id, 'status' => 'active', 'assigned_at' => now(),
            'revoked_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$super->id.'/role', ['role_id' => $role])->assertForbidden();
        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id.'/role', ['role_id' => $foreignRole])->assertNotFound();
    }

    private function role(string $tenantId, string $name): int
    {
        return (int) DB::table('identity_roles')->insertGetId([
            'tenant_id' => $tenantId, 'name' => $name, 'code' => strtolower(str_replace(' ', '-', $name)),
            'role_class' => 'custom', 'level' => 0, 'is_system' => false, 'grants_all_permissions' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
