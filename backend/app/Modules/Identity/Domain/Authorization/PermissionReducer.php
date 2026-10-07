<?php

namespace Modules\Identity\Domain\Authorization;

final class PermissionReducer
{
    /**
     * @phpstan-type DecisionMap array<string, PermissionDecision>
     *
     * @param DecisionMap $roleDecisions
     * @param DecisionMap $userOverrides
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
