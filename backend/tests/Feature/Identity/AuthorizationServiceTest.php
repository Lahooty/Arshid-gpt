<?php

namespace Tests\\Feature\\Identity;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Identity\\Application\\Authorization\\AuthorizationService;
use Modules\\Identity\\Domain\\Authorization\\PermissionDecision;
use Modules\\Identity\\Domain\\Authorization\\PermissionReducer;
use Modules\\Identity\\Infrastructure\\Persistence\\EloquentPermissionAssignmentRepository;
use Tests\\TestCase;

final class AuthorizationServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorization_is_tenant_scoped(): void
    {
        $userId = DB::table('users')->insertGetId(['name' => 'Tenant Test', 'email' => 'tenant-test@example.test', 'password' => 'hashed']);
        $membershipId = DB::table('identity_memberships')->insertGetId(['tenant_id' => 'tenant-a', 'user_id' => $userId, 'status' => 'active']);
        $permissionId = DB::table('identity_permissions')->insertGetId(['resource' => 'content', 'action' => 'publish', 'key' => 'content.publish']);
        $roleId = DB::table('identity_roles')->insertGetId(['tenant_id' => 'tenant-a', 'name' => 'editor']);
        $groupId = DB::table('identity_groups')->insertGetId(['tenant_id' => 'tenant-a', 'name' => 'editors']);
        DB::table('identity_group_roles')->insert(['group_id' => $groupId, 'role_id' => $roleId]);
        DB::table('identity_user_groups')->insert(['membership_id' => $membershipId, 'group_id' => $groupId]);
        DB::table('identity_role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'effect' => PermissionDecision::ALLOW->value]);

        $service = new AuthorizationService(new EloquentPermissionAssignmentRepository(), new PermissionReducer);
        self::assertTrue($service->allows('tenant-a', $userId, 'content.publish'));
        self::assertFalse($service->allows('tenant-b', $userId, 'content.publish'));
    }

    public function test_user_deny_override_beats_role_allow(): void
    {
        $userId = DB::table('users')->insertGetId(['name' => 'Override Test', 'email' => 'override-test@example.test', 'password' => 'hashed']);
        DB::table('identity_memberships')->insertGetId(['tenant_id' => 'tenant-a', 'user_id' => $userId, 'status' => 'active']);
        $permissionId = DB::table('identity_permissions')->insertGetId(['resource' => 'content', 'action' => 'publish', 'key' => 'content.publish']);
        $roleId = DB::table('identity_roles')->insertGetId(['tenant_id' => 'tenant-a', 'name' => 'editor']);
        $groupId = DB::table('identity_groups')->insertGetId(['tenant_id' => 'tenant-a', 'name' => 'editors']);
        DB::table('identity_group_roles')->insert(['group_id' => $groupId, 'role_id' => $roleId]);
        DB::table('identity_user_groups')->insert(['membership_id' => DB::table('identity_memberships')->where('user_id', $userId)->value('id'), 'group_id' => $groupId]);
        DB::table('identity_role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId, 'effect' => PermissionDecision::ALLOW->value]);
        DB::table('identity_user_permission_overrides')->insert(['tenant_id' => 'tenant-a', 'user_id' => $userId, 'permission_id' => $permissionId, 'effect' => PermissionDecision::DENY->value]);

        $service = new AuthorizationService(new EloquentPermissionAssignmentRepository(), new PermissionReducer);
        self::assertFalse($service->allows('tenant-a', $userId, 'content.publish'));
    }
}
