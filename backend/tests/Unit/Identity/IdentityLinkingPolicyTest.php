<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use Modules\Identity\Application\Authentication\AuthenticationMethod;
use Modules\Identity\Application\Authentication\IdentityLinkingPolicy;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IdentityLinkingPolicyTest extends TestCase
{
    public function test_unverified_identity_cannot_be_linked(): void
    {
        $this->expectException(RuntimeException::class);

        (new IdentityLinkingPolicy())->assertCanLink(AuthenticationMethod::EMAIL, false, false);
    }

    public function test_external_identity_cannot_auto_merge_without_authenticated_account(): void
    {
        $this->expectException(RuntimeException::class);

        (new IdentityLinkingPolicy())->assertCanLink(AuthenticationMethod::GOOGLE, true, false);
    }

    public function test_verified_external_identity_can_be_explicitly_linked_by_authenticated_user(): void
    {
        (new IdentityLinkingPolicy())->assertCanLink(AuthenticationMethod::APPLE, true, true);
        self::assertTrue(true);
    }
}