<?php

namespace Modules\Identity\Domain\Authorization;

final class PermissionReducer
{
    /**
     * @param array<string, PermissionDecision>  $roleDecisions
     * @param array<string, PermissionDecision>  $userOverrides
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
