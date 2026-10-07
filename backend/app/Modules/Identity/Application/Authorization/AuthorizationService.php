<?php

namespace Modules\\Identity\\Application\\Authorization;

use Modules\\Identity\\Domain\\Authorization\\PermissionDecision;
use Modules\\Identity\\Domain\\Authorization\\PermissionIdentifier;
use Modules\\Identity\\Domain\\Authorization\\PermissionReducer;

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

        $decision = $this->reducer->decide(
            PermissionIdentifier::fromKey($permission),
            $this->assignments->roleDecisions($tenantId, $userId),
            $this->assignments->userOverrides($tenantId, $userId),
        );

        return $decision === PermissionDecision::ALLOW;
    }
}
