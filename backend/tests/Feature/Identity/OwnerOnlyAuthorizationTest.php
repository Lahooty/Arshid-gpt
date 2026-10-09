<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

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
        $membershipId = DB::table('identity_memberships')->insertGetId([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $permissionId = DB::table('identity_permissions')->where('key', 'settings.site.type.change')->value('id');
        self::assertNotNull($permissionId);

        $roleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => $tenantId,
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
            'tenant_id' => $tenantId,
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
            'membership_id' => $membershipId,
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

        self::assertTrue($authorization->allows($tenantId, (int) $owner->id, 'settings.site.type.change'));
        self::assertFalse($authorization->allows($tenantId, $userId, 'settings.site.type.change'));

        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'permission_id' => $permissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::assertTrue($authorization->allows($tenantId, $userId, 'settings.site.type.change'));
    }
}
