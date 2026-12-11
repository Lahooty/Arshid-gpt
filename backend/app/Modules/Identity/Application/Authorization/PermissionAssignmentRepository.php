<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authorization;

use Modules\Identity\Domain\Authorization\PermissionDecision;

interface PermissionAssignmentRepository
{
    public function permissionExists(string $permissionKey): bool;

    /** @return array<string, PermissionDecision> */
    public function roleDecisions(int $userId): array;

    /**
     * Return active responsibility permission assignments with their policy.
     *
     * @return array<int, array{key: string, effect: string, scope: array<string, mixed>|null, constraints: array<string, mixed>|null}>
     */
    public function responsibilityAssignments(int $userId): array;

    /** @return array<string, PermissionDecision> */
    public function userOverrides(int $userId): array;

    public function roleGrantsAllPermissions(int $userId): bool;

    public function userExists(int $userId): bool;

    public function isOwner(int $userId): bool;

    public function isSuperAdmin(int $userId): bool;
}
