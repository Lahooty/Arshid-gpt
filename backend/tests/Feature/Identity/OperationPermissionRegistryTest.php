<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OperationPermissionRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_permission_used_by_member_listing_business_profile_content_pages_and_responsibility_routes_is_registered(): void
    {
        $expected = [
            'business.profile.view' => ['resource' => 'business.profile', 'action' => 'view'],
            'business.profile.update' => ['resource' => 'business.profile', 'action' => 'update'],
            'content.pages.view' => ['resource' => 'content.pages', 'action' => 'view'],
            'content.pages.create' => ['resource' => 'content.pages', 'action' => 'create'],
            'content.pages.update' => ['resource' => 'content.pages', 'action' => 'update'],
            'content.pages.delete' => ['resource' => 'content.pages', 'action' => 'delete'],
            'identity.members.view' => ['resource' => 'identity.members', 'action' => 'view'],
            'identity.responsibilities.view' => ['resource' => 'identity.responsibilities', 'action' => 'view'],
            'identity.responsibilities.manage' => ['resource' => 'identity.responsibilities', 'action' => 'manage'],
            'identity.responsibilities.assign' => ['resource' => 'identity.responsibilities', 'action' => 'assign'],
            'identity.responsibilities.approve' => ['resource' => 'identity.responsibilities', 'action' => 'approve'],
        ];

        foreach ($expected as $key => $parts) {
            $permission = DB::table('identity_permissions')->where('key', $key)->first();

            self::assertNotNull($permission, sprintf('Permission [%s] must be registered.', $key));
            self::assertSame($parts['resource'], $permission->resource);
            self::assertSame($parts['action'], $permission->action);
        }
    }

    public function test_permission_registration_does_not_create_role_grants_implicitly(): void
    {
        $permissionIds = DB::table('identity_permissions')
            ->whereIn('key', [
                'business.profile.view',
                'business.profile.update',
                'content.pages.view',
                'content.pages.create',
                'content.pages.update',
                'content.pages.delete',
                'identity.members.view',
                'identity.responsibilities.view',
                'identity.responsibilities.manage',
                'identity.responsibilities.assign',
                'identity.responsibilities.approve',
            ])
            ->pluck('id');

        self::assertCount(11, $permissionIds);
        self::assertSame(
            0,
            DB::table('identity_role_permissions')->whereIn('permission_id', $permissionIds)->count(),
        );
        self::assertSame(
            0,
            DB::table('identity_user_permission_overrides')->whereIn('permission_id', $permissionIds)->count(),
        );
        self::assertSame(
            0,
            DB::table('identity_responsibility_permissions')->whereIn('permission_id', $permissionIds)->count(),
        );
    }
}
