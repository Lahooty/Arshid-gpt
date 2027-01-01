<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\Authorization\PermissionAssignmentRepository;
use Modules\Identity\Domain\Authorization\PermissionDecision;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use PHPUnit\Framework\TestCase;

final class AuthorizationServiceTest extends TestCase
{
    public function test_registered_permissions_respect_user_deny_and_unknown_keys_fail_closed(): void
    {
        $repository = new class implements PermissionAssignmentRepository
        {
            public function permissionExists(string $permissionKey): bool
            {
                return in_array($permissionKey, ['users.view', 'users.delete'], true);
            }

            public function roleDecisions(int $userId): array
            {
                return [];
            }

            public function responsibilityAssignments(int $userId): array
            {
                return [];
            }

            public function userOverrides(int $userId): array
            {
                return ['users.delete' => PermissionDecision::DENY];
            }

            public function roleGrantsAllPermissions(int $userId): bool
            {
                return true;
            }

            public function userExists(int $userId): bool
            {
                return true;
            }

            public function isOwner(int $userId): bool
            {
                return false;
            }

            public function isSuperAdmin(int $userId): bool
            {
                return false;
            }
        };
        $service = new AuthorizationService($repository, new PermissionReducer);
        self::assertTrue($service->allows(1, 'users.view'));
        self::assertFalse($service->allows(1, 'users.delete'));
        self::assertFalse($service->allows(1, 'users.unregistered'));
        self::assertFalse($service->allows(1, ''));
    }

    public function test_actual_owner_has_full_control_for_registered_permissions_but_not_unknown_keys(): void
    {
        $repository = new class implements PermissionAssignmentRepository
        {
            public function permissionExists(string $permissionKey): bool
            {
                return in_array($permissionKey, ['users.delete', 'settings.site.type.change'], true);
            }

            public function roleDecisions(int $userId): array
            {
                return [];
            }

            public function responsibilityAssignments(int $userId): array
            {
                return [];
            }

            public function userOverrides(int $userId): array
            {
                return ['users.delete' => PermissionDecision::DENY];
            }

            public function roleGrantsAllPermissions(int $userId): bool
            {
                return false;
            }

            public function userExists(int $userId): bool
            {
                return true;
            }

            public function isOwner(int $userId): bool
            {
                return true;
            }

            public function isSuperAdmin(int $userId): bool
            {
                return false;
            }
        };
        $service = new AuthorizationService($repository, new PermissionReducer);
        self::assertTrue($service->allows(1, 'users.delete'));
        self::assertTrue($service->allows(1, 'settings.site.type.change'));
        self::assertFalse($service->allows(1, 'owner.unregistered'));
    }

    public function test_missing_user_is_denied_without_tenant_context(): void
    {
        $repository = new class implements PermissionAssignmentRepository
        {
            public function permissionExists(string $permissionKey): bool
            {
                return true;
            }

            public function roleDecisions(int $userId): array
            {
                return [];
            }

            public function responsibilityAssignments(int $userId): array
            {
                return [];
            }

            public function userOverrides(int $userId): array
            {
                return [];
            }

            public function roleGrantsAllPermissions(int $userId): bool
            {
                return true;
            }

            public function userExists(int $userId): bool
            {
                return false;
            }

            public function isOwner(int $userId): bool
            {
                return false;
            }

            public function isSuperAdmin(int $userId): bool
            {
                return false;
            }
        };
        $service = new AuthorizationService($repository, new PermissionReducer);
        self::assertFalse($service->allows(404, 'settings.site.update'));
    }
}
