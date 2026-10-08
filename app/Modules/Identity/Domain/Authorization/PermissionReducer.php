<?php

namespace Modules\Identity\Domain\Authorization;

final class PermissionReducer
{
    /**
     * @phpstan-param array<string, PermissionDecision> $roleDecisions
     * @phpstan-param array<string, PermissionDecision> $userOverrides
     */
    public function decide(
        PermissionIdentifier $permission,
        array $roleDecisions,
        array $userOverrides,
    ): PermissionDecision {
        $key = $permission->key();

        return $userOverrides[$key]
            ?? $roleDecisions[$key]
            ?? PermissionDecision::DENY;
    }
}
