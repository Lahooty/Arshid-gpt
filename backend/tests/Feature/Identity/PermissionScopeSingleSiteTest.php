<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class PermissionScopeSingleSiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_and_group_permissions_are_combined_and_user_override_has_final_precedence(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Permission Owner',
            'permission-scope-owner@example.test',
            'StrongPass9!',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create(['status' => 'active']);

        $directPermissionId = $this->permission('identity.test.direct.view');
        $groupPermissionId = $this->permission('identity.test.group.edit');

        $directRoleId = $this->role('Direct role');
        $groupRoleId = $this->role('Group role');
        $wildcardRoleId = $this->role('Wildcard group role');
        DB::table('identity_roles')->where('id', $wildcardRoleId)->update(['grants_all_permissions' => true]);

        $groupId = DB::table('identity_groups')->insertGetId([
            'name' => 'Permission scope group',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $wildcardGroupId = DB::table('identity_groups')->insertGetId([
            'name' => 'Wildcard permission group',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('identity_role_permissions')->insert([
            [
                'role_id' => $directRoleId,
                'permission_id' => $directPermissionId,
                'effect' => 'allow',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'role_id' => $groupRoleId,
                'permission_id' => $groupPermissionId,
                'effect' => 'allow',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('identity_user_roles')->insert([
            'user_id' => $member->id,
            'role_id' => $directRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_group_roles')->insert([
            'group_id' => $groupId,
            'role_id' => $groupRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_user_groups')->insert([
            [
                'user_id' => $member->id,
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'user_id' => $member->id,
                'group_id' => $wildcardGroupId,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('identity_group_roles')->insert([
            'group_id' => $wildcardGroupId,
            'role_id' => $wildcardRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->permission('identity.test.wildcard.access');

        $authorization = new AuthorizationService(
            new EloquentPermissionAssignmentRepository(),
            new PermissionReducer(),
        );

        self::assertTrue($authorization->allows((int) $member->id, 'identity.test.direct.view'));
        self::assertTrue($authorization->allows((int) $member->id, 'identity.test.group.edit'));
        self::assertTrue($authorization->allows((int) $member->id, 'identity.test.wildcard.access'));

        DB::table('identity_role_permissions')->insert([
            'role_id' => $groupRoleId,
            'permission_id' => $directPermissionId,
            'effect' => 'deny',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertFalse($authorization->allows((int) $member->id, 'identity.test.direct.view'));

        DB::table('identity_user_permission_overrides')->insert([
            'user_id' => $member->id,
            'permission_id' => $directPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        self::assertTrue($authorization->allows((int) $member->id, 'identity.test.direct.view'));
        self::assertTrue($authorization->allows((int) $owner->id, 'identity.test.direct.view'));
    }

    public function test_suspended_and_deleted_users_do_not_receive_permissions(): void
    {
        $this->permission('identity.test.active.only');
        $suspended = User::factory()->create(['status' => 'suspended']);
        $deleted = User::factory()->create(['status' => 'deleted', 'deleted_at' => now()]);

        $authorization = new AuthorizationService(
            new EloquentPermissionAssignmentRepository(),
            new PermissionReducer(),
        );

        self::assertFalse($authorization->allows((int) $suspended->id, 'identity.test.active.only'));
        self::assertFalse($authorization->allows((int) $deleted->id, 'identity.test.active.only'));
    }

    public function test_permission_and_role_assignment_tables_are_installation_scoped_not_tenant_scoped(): void
    {
        foreach ([
            'identity_permissions',
            'identity_roles',
            'identity_role_permissions',
            'identity_user_roles',
            'identity_groups',
            'identity_group_roles',
            'identity_user_groups',
            'identity_user_permission_overrides',
        ] as $table) {
            self::assertFalse(Schema::hasColumn($table, 'tenant_id'), $table.' must not contain tenant_id.');
        }
    }

    private function permission(string $key): int
    {
        return (int) DB::table('identity_permissions')->insertGetId([
            'resource' => substr($key, 0, strrpos($key, '.')),
            'action' => substr($key, strrpos($key, '.') + 1),
            'key' => $key,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function role(string $name): int
    {
        return (int) DB::table('identity_roles')->insertGetId([
            'name' => $name,
            'code' => strtolower(str_replace(' ', '_', $name)).'_'.uniqid(),
            'role_class' => 'custom',
            'level' => 10,
            'is_system' => false,
            'grants_all_permissions' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
