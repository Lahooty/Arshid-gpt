<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authorization;

use InvalidArgumentException;
use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;
use Modules\Identity\Domain\Authorization\PermissionDecision;
use Modules\Identity\Domain\Authorization\PermissionIdentifier;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Domain\Authorization\ResponsibilityPolicyEvaluator;

final class AuthorizationService
{
    public function __construct(
        private PermissionAssignmentRepository $assignments,
        private PermissionReducer $reducer,
        private ResponsibilityPolicyEvaluator $responsibilityPolicies = new ResponsibilityPolicyEvaluator,
    ) {}

    /**
     * Check account-level permission grants that do not depend on a specific operation context.
     *
     * Responsibility grants with a scope or constraints are intentionally not considered here.
     */
    public function allows(string $tenantId, int $userId, string $permission): bool
    {
        return $this->decide($tenantId, $userId, $permission, null);
    }

    /**
     * Check permission grants for an operation using trusted, server-loaded resource context.
     *
     * Callers must derive context from the persisted resource and validated operation, not trust
     * client-supplied values for fields such as amount, discount, status, or assigned_user_id.
     *
     * @param array<string, mixed> $context
     */
    public function allowsForContext(string $tenantId, int $userId, string $permission, array $context): bool
    {
        return $this->decide($tenantId, $userId, $permission, $context);
    }

    /** @param array<string, mixed>|null $context */
    private function decide(string $tenantId, int $userId, string $permission, ?array $context): bool
    {
        try {
            $permissionKey = PermissionIdentifier::fromKey($permission)->key();
        } catch (InvalidArgumentException) {
            return false;
        }

        // Unknown permissions must fail closed before Owner, Super Admin, or wildcard-role shortcuts.
        if (! $this->assignments->permissionExists($permissionKey)) {
            return false;
        }

        if (! $this->assignments->userBelongsToTenant($tenantId, $userId)) {
            return false;
        }

        // Ownership is an account invariant, not a role. The authenticated account owner
        // has full control and cannot be constrained by role-level DENY overrides.
        if ($this->assignments->isOwner($tenantId, $userId)) {
            return true;
        }

        $overrides = $this->assignments->userOverrides($tenantId, $userId);

        // Owner-only permissions cannot be inherited from roles, groups, or wildcard/admin roles.
        // A non-owner requires an explicit per-user ALLOW override.
        if (OwnerOnlyPermission::contains($permissionKey)) {
            return ($overrides[$permissionKey] ?? null) === PermissionDecision::ALLOW;
        }

        // A Super Admin is a separately approved authority assignment, not a group-code label.
        // It grants site-wide permissions but never bypasses the Owner-only guard above.
        if ($this->assignments->isSuperAdmin($tenantId, $userId)) {
            return true;
        }

        if (($overrides[$permissionKey] ?? null) === PermissionDecision::DENY) {
            return false;
        }

        if (($overrides[$permissionKey] ?? null) === PermissionDecision::ALLOW) {
            return true;
        }

        $decisions = $this->assignments->roleDecisions($tenantId, $userId);
        if ($this->assignments->roleGrantsAllPermissions($tenantId, $userId)) {
            $decisions[$permissionKey] ??= PermissionDecision::ALLOW;
        }

        if ($context !== null) {
            foreach ($this->assignments->responsibilityAssignments($tenantId, $userId) as $assignment) {
                if ($assignment['key'] !== $permissionKey) {
                    continue;
                }

                if (! $this->responsibilityPolicies->allows(
                    $assignment['scope'],
                    $assignment['constraints'],
                    $userId,
                    $context,
                )) {
                    continue;
                }

                $decision = PermissionDecision::from($assignment['effect']);
                $current = $decisions[$permissionKey] ?? null;
                $decisions[$permissionKey] = (
                    $current === PermissionDecision::DENY
                    || $decision === PermissionDecision::DENY
                )
                    ? PermissionDecision::DENY
                    : PermissionDecision::ALLOW;
            }
        }

        return $this->reducer->decide(
            PermissionIdentifier::fromKey($permissionKey),
            $decisions,
            [],
        ) === PermissionDecision::ALLOW;
    }
}
