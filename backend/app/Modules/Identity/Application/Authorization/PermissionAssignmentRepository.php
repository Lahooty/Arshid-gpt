<?php

namespace Modules\\Identity\\Application\\Authorization;

use Modules\\Identity\\Domain\\Authorization\\PermissionDecision;

interface PermissionAssignmentRepository
{
    /** @return array<string, PermissionDecision> */
    public function roleDecisions(string $tenantId, int $userId): array;

    /** @return array<string, PermissionDecision> */
    public function userOverrides(string $tenantId, int $userId): array;

    public function userBelongsToTenant(string $tenantId, int $userId): bool;
}
