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
    public function test_registered_permissions_respect_explicit_user_deny_and_unknown_keys_fail_closed(): void
    {
        $repository = new class implements PermissionAssignmentRepository
        {
            public function permissionExists(string $permissionKey): bool
            {
                return in_array($permissionKey, ['users.view', 'users.delete'], true);
            }

            public function permissionExists(string $permissionKey): bool
            {
                return in_array($permissionKey, ['users.delete', 'settings.site.type.change'], true);
            }

            public function roleDecisions(string $tenantId, int $userId): array
            {
                return [];
            }

            public function responsibilityAssignments(string $tenantId, int $userId): array
            {
                return [];
            }

            public function userOverrides(string $tenantId, int $userId): array
            {
                return ['users.delete' => PermissionDecision::DENY];
            }

            public function roleGrantsAllPermissions(string $tenantId, int $userId): bool
            {
                return true;
            }

            public function userBelongsToTenant(string $tenantId, int $userId): bool
            {
                return true;
            }

            public function isOwner(string $tenantId, int $userId): bool
            {
                return false;
            }

            public function isSuperAdmin(string $tenantId, int $userId): bool
            {
                return false;
            }
        };

        $service = new AuthorizationService($repository, new PermissionReducer);

        self::assertTrue($service->allows('tenant-1', 1, 'users.view'));
        self::assertFalse($service->allows('tenant-1', 1, 'users.delete'));
        self::assertFalse($service->allows('tenant-1', 1, 'users.unregistered'));
    }

    public function test_actual_owner_has_full_control_even_with_an_explicit_deny_override(): void
    {
        $repository = new class implements PermissionAssignmentRepository
        {
            public function permissionExists(string $permissionKey): bool
            {
                return true;
            }

            public function roleDecisions(string $tenantId, int $userId): array
            {
                return [];
            }

            public function responsibilityAssignments(string $tenantId, int $userId): array
            {
                return [];
            }

            public function userOverrides(string $tenantId, int $userId): array
            {
                return ['users.delete' => PermissionDecision::DENY];
            }

            public function roleGrantsAllPermissions(string $tenantId, int $userId): bool
            {
                return false;
            }

            public function userBelongsToTenant(string $tenantId, int $userId): bool
            {
                return true;
            }

            public function isOwner(string $tenantId, int $userId): bool
            {
                return true;
            }

            public function isSuperAdmin(string $tenantId, int $userId): bool
            {
                return false;
            }
        };

        $service = new AuthorizationService($repository, new PermissionReducer);

        self::assertTrue($service->allows('tenant-1', 1, 'users.delete'));
        self::assertTrue($service->allows('tenant-1', 1, 'settings.site.type.change'));
        self::assertFalse($service->allows('tenant-1', 1, 'owner.unregistered'));
    }

    public function test_user_outside_account_tenant_is_denied(): void
    {
        $repository = new class implements PermissionAssignmentRepository
        {
            public function permissionExists(string $permissionKey): bool
            {
                return true;
            }

            public function roleDecisions(string $tenantId, int $userId): array
            {
                return [];
            }

            public function responsibilityAssignments(string $tenantId, int $userId): array
            {
                return [];
            }

            public function userOverrides(string $tenantId, int $userId): array
            {
                return [];
            }

            public function roleGrantsAllPermissions(string $tenantId, int $userId): bool
            {
                return true;
            }

            public function userBelongsToTenant(string $tenantId, int $userId): bool
            {
                return false;
            }

            public function isOwner(string $tenantId, int $userId): bool
            {
                return false;
            }

            public function isSuperAdmin(string $tenantId, int $userId): bool
            {
                return false;
            }
        };

        $service = new AuthorizationService($repository, new PermissionReducer);

        self::assertFalse($service->allows('tenant-1', 1, 'settings.site.update'));
    }
}
