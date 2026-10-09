<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authorization;

use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;
use Modules\Identity\Domain\Authorization\PermissionDecision;
use Modules\Identity\Domain\Authorization\PermissionIdentifier;
use Modules\Identity\Domain\Authorization\PermissionReducer;

final class AuthorizationService
{
    public function __construct(
        private PermissionAssignmentRepository $assignments,
        private PermissionReducer $reducer,
    ) {}

    public function allows(string $tenantId, int $userId, string $permission): bool
    {
        if (! $this->assignments->userBelongsToTenant($tenantId, $userId)) {
            return false;
        }

        // Ownership is an account invariant, not a role. The authenticated account owner
        // has full control and cannot be constrained by role-level DENY overrides.
        if ($this->assignments->isOwner($tenantId, $userId)) {
            return true;
        }

        $permissionKey = PermissionIdentifier::fromKey($permission)->key();

        // Owner-only permissions cannot be inherited from roles, groups, or wildcard/admin roles.
        // A non-owner requires an explicit per-user ALLOW override.
        if (OwnerOnlyPermission::contains($permissionKey)) {
            return ($this->assignments->userOverrides($tenantId, $userId)[$permissionKey] ?? null)
                === PermissionDecision::ALLOW;
        }

        // A Super Admin is a separately approved authority assignment, not a group-code label.
        // It grants site-wide permissions but never bypasses the Owner-only guard above.
        if ($this->assignments->isSuperAdmin($tenantId, $userId)) {
            return true;
        }

        $overrides = $this->assignments->userOverrides($tenantId, $userId);

        if (($overrides[$permissionKey] ?? null) === PermissionDecision::DENY) {
            return false;
        }

        if (($overrides[$permissionKey] ?? null) === PermissionDecision::ALLOW) {
            return true;
        }

        $roleDecisions = $this->assignments->roleDecisions($tenantId, $userId);
        if ($this->assignments->roleGrantsAllPermissions($tenantId, $userId)) {
            $roleDecisions[$permissionKey] ??= PermissionDecision::ALLOW;
        }

        $decision = $this->reducer->decide(
            PermissionIdentifier::fromKey($permissionKey),
            $roleDecisions,
            [],
        );

        return $decision === PermissionDecision::ALLOW;
    }
}
