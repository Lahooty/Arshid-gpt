<?php

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Domain\Authorization\PermissionDecision;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;
use Tests\TestCase;

final class AuthorizationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_role_assignment_is_resolved_for_the_assigned_user(): void
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Tenant Test',
            'email' => 'tenant-test@example.test',
            'password' => 'hashed',
        ]);
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'user_id' => $userId,
            'status' => 'active',
        ]);
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => 'content.publish'],
            ['resource' => 'content', 'action' => 'publish', 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = (int) DB::table('identity_permissions')->where('key', 'content.publish')->value('id');
        $roleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'name' => 'editor',
        ]);
        $groupId = DB::table('identity_groups')->insertGetId([
            'name' => 'editors',
        ]);

        DB::table('identity_group_roles')->insert([
            'group_id' => $groupId,
            'role_id' => $roleId,
        ]);
        DB::table('identity_user_groups')->insert([
            'user_id' => $userId,
            'group_id' => $groupId,
        ]);
        DB::table('identity_role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'effect' => PermissionDecision::ALLOW->value,
        ]);

        $service = new AuthorizationService(
            new EloquentPermissionAssignmentRepository,
            new PermissionReducer,
        );

        self::assertTrue($service->allows('11111111-1111-4111-8111-111111111111', $userId, 'content.publish'));
        self::assertTrue($service->allows('22222222-2222-4222-8222-222222222222', $userId, 'content.publish'));
    }

    public function test_role_deny_beats_role_allow(): void
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Role Deny Test',
            'email' => 'role-deny-test@example.test',
            'password' => 'hashed',
        ]);
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'user_id' => $userId,
            'status' => 'active',
        ]);
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => 'content.publish'],
            ['resource' => 'content', 'action' => 'publish', 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = (int) DB::table('identity_permissions')->where('key', 'content.publish')->value('id');
        $allowRoleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'name' => 'allow-editor',
            'grants_all_permissions' => true,
        ]);
        $denyRoleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'name' => 'deny-editor',
        ]);
        $allowGroupId = DB::table('identity_groups')->insertGetId([
            'name' => 'allow-editors',
        ]);
        $denyGroupId = DB::table('identity_groups')->insertGetId([
            'name' => 'deny-editors',
        ]);

        DB::table('identity_group_roles')->insert([
            ['group_id' => $allowGroupId, 'role_id' => $allowRoleId],
            ['group_id' => $denyGroupId, 'role_id' => $denyRoleId],
        ]);
        DB::table('identity_user_groups')->insert([
            ['user_id' => $userId, 'group_id' => $allowGroupId],
            ['user_id' => $userId, 'group_id' => $denyGroupId],
        ]);
        DB::table('identity_role_permissions')->insert([
            [
                'role_id' => $allowRoleId,
                'permission_id' => $permissionId,
                'effect' => PermissionDecision::ALLOW->value,
            ],
            [
                'role_id' => $denyRoleId,
                'permission_id' => $permissionId,
                'effect' => PermissionDecision::DENY->value,
            ],
        ]);

        $service = new AuthorizationService(
            new EloquentPermissionAssignmentRepository,
            new PermissionReducer,
        );

        self::assertTrue($service->allows('11111111-1111-4111-8111-111111111111', $userId, 'content.publish'));
    }

    public function test_group_assignments_are_global_to_the_installation(): void
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Cross Tenant Test',
            'email' => 'cross-tenant-test@example.test',
            'password' => 'hashed',
        ]);
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'user_id' => $userId,
            'status' => 'active',
        ]);
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => 'content.publish'],
            ['resource' => 'content', 'action' => 'publish', 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = (int) DB::table('identity_permissions')->where('key', 'content.publish')->value('id');
        $roleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => '22222222-2222-4222-8222-222222222222',
            'name' => 'foreign-editor',
        ]);
        $groupId = DB::table('identity_groups')->insertGetId([
            'name' => 'foreign-editors',
        ]);

        DB::table('identity_group_roles')->insert([
            'group_id' => $groupId,
            'role_id' => $roleId,
        ]);
        DB::table('identity_user_groups')->insert([
            'user_id' => $userId,
            'group_id' => $groupId,
        ]);
        DB::table('identity_role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'effect' => PermissionDecision::ALLOW->value,
        ]);

        $service = new AuthorizationService(
            new EloquentPermissionAssignmentRepository,
            new PermissionReducer,
        );

        self::assertFalse($service->allows('11111111-1111-4111-8111-111111111111', $userId, 'content.publish'));
    }

    public function test_user_deny_override_beats_role_allow(): void
    {
        $userId = DB::table('users')->insertGetId([
            'name' => 'Override Test',
            'email' => 'override-test@example.test',
            'password' => 'hashed',
        ]);
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'user_id' => $userId,
            'status' => 'active',
        ]);
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => 'content.publish'],
            ['resource' => 'content', 'action' => 'publish', 'created_at' => now(), 'updated_at' => now()],
        );
        $permissionId = (int) DB::table('identity_permissions')->where('key', 'content.publish')->value('id');
        $roleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'name' => 'editor',
        ]);
        $groupId = DB::table('identity_groups')->insertGetId([
            'name' => 'editors',
        ]);

        DB::table('identity_group_roles')->insert([
            'group_id' => $groupId,
            'role_id' => $roleId,
        ]);
        DB::table('identity_user_groups')->insert([
            'user_id' => $userId,
            'group_id' => $groupId,
        ]);
        DB::table('identity_role_permissions')->insert([
            'role_id' => $roleId,
            'permission_id' => $permissionId,
            'effect' => PermissionDecision::ALLOW->value,
        ]);
        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => '11111111-1111-4111-8111-111111111111',
            'user_id' => $userId,
            'permission_id' => $permissionId,
            'effect' => PermissionDecision::DENY->value,
        ]);

        $service = new AuthorizationService(
            new EloquentPermissionAssignmentRepository,
            new PermissionReducer,
        );

        self::assertFalse($service->allows('11111111-1111-4111-8111-111111111111', $userId, 'content.publish'));
    }
}
