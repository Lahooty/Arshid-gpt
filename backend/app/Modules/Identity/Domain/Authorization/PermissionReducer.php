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

    /**
     * Reduce permissions using the trusted account owner identity.
     *
     * Application services must obtain $accountOwnerUserId from the account
     * record, never from request input, role names, or group membership.
     *
     * @phpstan-param array<string, PermissionDecision> $roleDecisions
     * @phpstan-param array<string, PermissionDecision> $userOverrides
     */
    public function decideForAccount(
        PermissionIdentifier $permission,
        string $actorUserId,
        string $accountOwnerUserId,
        array $roleDecisions,
        array $userOverrides,
    ): PermissionDecision {
        $ordinaryDecision = $this->decide(
            $permission,
            $roleDecisions,
            $userOverrides,
        );

        return (new OwnerAuthorizationPolicy)->resolvePermission(
            $actorUserId,
            $accountOwnerUserId,
            $ordinaryDecision,
        );
    }
}
