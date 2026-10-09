<?php

namespace Tests\Unit\Identity;

use Modules\Identity\Domain\Authorization\PermissionDecision;
use Modules\Identity\Domain\Authorization\PermissionIdentifier;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use PHPUnit\Framework\TestCase;

final class PermissionReducerTest extends TestCase
{
    public function test_default_is_deny(): void
    {
        self::assertSame(
            PermissionDecision::DENY,
            (new PermissionReducer)->decide(
                new PermissionIdentifier('content', 'publish'),
                [],
                [],
            ),
        );
    }

    public function test_role_allow_grants_permission(): void
    {
        self::assertSame(
            PermissionDecision::ALLOW,
            (new PermissionReducer)->decide(
                new PermissionIdentifier('content', 'publish'),
                ['content.publish' => PermissionDecision::ALLOW],
                [],
            ),
        );
    }

    public function test_user_override_has_precedence_over_role(): void
    {
        self::assertSame(
            PermissionDecision::ALLOW,
            (new PermissionReducer)->decide(
                new PermissionIdentifier('content', 'publish'),
                ['content.publish' => PermissionDecision::DENY],
                ['content.publish' => PermissionDecision::ALLOW],
            ),
        );
    }

    public function test_user_deny_has_precedence_over_role_allow(): void
    {
        self::assertSame(
            PermissionDecision::DENY,
            (new PermissionReducer)->decide(
                new PermissionIdentifier('content', 'publish'),
                ['content.publish' => PermissionDecision::ALLOW],
                ['content.publish' => PermissionDecision::DENY],
            ),
        );
    }

    public function test_permission_identifier_is_stable_resource_action_key(): void
    {
        $permission = PermissionIdentifier::fromKey('content.slug.update');

        self::assertSame('content', $permission->resource);
        self::assertSame('slug.update', $permission->action);
        self::assertSame('content.slug.update', $permission->key());
    }

    public function test_account_owner_overrides_an_ordinary_deny(): void
    {
        self::assertSame(
            PermissionDecision::ALLOW,
            (new PermissionReducer)->decideForAccount(
                new PermissionIdentifier('content', 'publish'),
                'owner-id',
                'owner-id',
                ['content.publish' => PermissionDecision::DENY],
                ['content.publish' => PermissionDecision::DENY],
            ),
        );
    }

    public function test_super_admin_is_not_owner_and_does_not_bypass_denies(): void
    {
        self::assertSame(
            PermissionDecision::DENY,
            (new PermissionReducer)->decideForAccount(
                new PermissionIdentifier('content', 'publish'),
                'super-admin-id',
                'owner-id',
                ['content.publish' => PermissionDecision::DENY],
                [],
            ),
        );
    }
}
