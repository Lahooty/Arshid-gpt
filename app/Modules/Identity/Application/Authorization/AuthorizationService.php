<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authorization;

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

        $permissionKey = PermissionIdentifier::fromKey($permission)->key();
        $overrides = $this->assignments->userOverrides($tenantId, $userId);

        if (($overrides[$permissionKey] ?? null) === PermissionDecision::DENY) {
            return false;
        }

        if (($overrides[$permissionKey] ?? null) === PermissionDecision::ALLOW) {
            return true;
        }

        if ($this->assignments->roleGrantsAllPermissions($tenantId, $userId)) {
            return true;
        }

        $decision = $this->reducer->decide(
            PermissionIdentifier::fromKey($permissionKey),
            $this->assignments->roleDecisions($tenantId, $userId),
            [],
        );

        return $decision === PermissionDecision::ALLOW;
    }
}
