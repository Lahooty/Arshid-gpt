<?php

namespace Modules\Identity\Domain\Authorization;

/**
 * Enforces account ownership invariants for ordinary application operations.
 *
 * The caller must supply the owner ID read from the trusted account record.
 * Role names, group membership, client input, and permission overrides must
 * never be used as a substitute for that source of truth.
 */
final class OwnerAuthorizationPolicy
{
    public function isOwner(string $actorUserId, string $accountOwnerUserId): bool
    {
        return $actorUserId !== ''
            && $accountOwnerUserId !== ''
            && hash_equals($accountOwnerUserId, $actorUserId);
    }

    /**
     * The real Owner bypasses ordinary permission reduction for their account.
     */
    public function resolvePermission(
        string $actorUserId,
        string $accountOwnerUserId,
        PermissionDecision $ordinaryDecision,
    ): PermissionDecision {
        return $this->isOwner($actorUserId, $accountOwnerUserId)
            ? PermissionDecision::ALLOW
            : $ordinaryDecision;
    }

    /**
     * Fundamental changes to the primary site profile are Owner-only.
     * Other fundamental changes may be approved by the Owner or a verified
     * Super Admin membership supplied by the application layer.
     */
    public function mayApproveFundamentalChange(
        string $actorUserId,
        string $accountOwnerUserId,
        bool $hasSuperAdminMembership,
        bool $isPrimarySiteProfileChange,
    ): bool {
        if ($this->isOwner($actorUserId, $accountOwnerUserId)) {
            return true;
        }

        return ! $isPrimarySiteProfileChange && $hasSuperAdminMembership;
    }

    /**
     * Super Admin group membership is controlled exclusively by the Owner.
     */
    public function mayManageSuperAdminMembership(
        string $actorUserId,
        string $accountOwnerUserId,
    ): bool {
        return $this->isOwner($actorUserId, $accountOwnerUserId);
    }

    /**
     * Ownership cannot be granted, removed, or transferred by an ordinary
     * role, permission, group, workflow, or application operation.
     * Any exceptional recovery design requires a separate approved ADR.
     */
    public function mayTransferOwnershipThroughOrdinaryOperation(): bool
    {
        return false;
    }
}
