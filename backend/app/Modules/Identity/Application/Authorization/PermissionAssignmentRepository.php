<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authorization;

use Modules\Identity\Domain\Authorization\PermissionDecision;

interface PermissionAssignmentRepository
{
    /** @return array<string, PermissionDecision> */
    public function roleDecisions(string $tenantId, int $userId): array;

    /** @return array<string, PermissionDecision> */
    public function userOverrides(string $tenantId, int $userId): array;

    public function roleGrantsAllPermissions(string $tenantId, int $userId): bool;

    public function userBelongsToTenant(string $tenantId, int $userId): bool;

    public function isOwner(string $tenantId, int $userId): bool;

    public function isSuperAdmin(string $tenantId, int $userId): bool;
}
