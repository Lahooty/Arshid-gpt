<?php

namespace Tests\Unit\Identity;

use Modules\Identity\Domain\Authorization\OwnerAuthorizationPolicy;
use Modules\Identity\Domain\Authorization\PermissionDecision;
use PHPUnit\Framework\TestCase;

final class OwnerAuthorizationPolicyTest extends TestCase
{
    private OwnerAuthorizationPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new OwnerAuthorizationPolicy;
    }

    public function test_owner_identity_comes_only_from_account_owner_id(): void
    {
        self::assertTrue($this->policy->isOwner('user-owner', 'user-owner'));
        self::assertFalse($this->policy->isOwner('user-super-admin', 'user-owner'));
        self::assertFalse($this->policy->isOwner('', 'user-owner'));
        self::assertFalse($this->policy->isOwner('user-owner', ''));
    }

    public function test_actual_owner_bypasses_ordinary_permission_deny(): void
    {
        self::assertSame(
            PermissionDecision::ALLOW,
            $this->policy->resolvePermission(
                'user-owner',
                'user-owner',
                PermissionDecision::DENY,
            ),
        );
    }

    public function test_non_owner_keeps_ordinary_permission_decision(): void
    {
        self::assertSame(
            PermissionDecision::DENY,
            $this->policy->resolvePermission(
                'user-super-admin',
                'user-owner',
                PermissionDecision::DENY,
            ),
        );
    }

    public function test_primary_site_profile_fundamental_change_is_owner_only(): void
    {
        self::assertFalse(
            $this->policy->mayApproveFundamentalChange(
                'user-super-admin',
                'user-owner',
                true,
                true,
            ),
        );

        self::assertTrue(
            $this->policy->mayApproveFundamentalChange(
                'user-owner',
                'user-owner',
                false,
                true,
            ),
        );
    }

    public function test_super_admin_can_approve_other_fundamental_changes(): void
    {
        self::assertTrue(
            $this->policy->mayApproveFundamentalChange(
                'user-super-admin',
                'user-owner',
                true,
                false,
            ),
        );

        self::assertFalse(
            $this->policy->mayApproveFundamentalChange(
                'user-member',
                'user-owner',
                false,
                false,
            ),
        );
    }

    public function test_only_owner_can_manage_super_admin_membership(): void
    {
        self::assertTrue(
            $this->policy->mayManageSuperAdminMembership('user-owner', 'user-owner'),
        );

        self::assertFalse(
            $this->policy->mayManageSuperAdminMembership('user-super-admin', 'user-owner'),
        );
    }

    public function test_ordinary_operations_can_never_transfer_ownership(): void
    {
        self::assertFalse($this->policy->mayTransferOwnershipThroughOrdinaryOperation());
    }
}
