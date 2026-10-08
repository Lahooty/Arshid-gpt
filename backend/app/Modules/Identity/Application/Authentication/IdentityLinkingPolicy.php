<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

use RuntimeException;

final class IdentityLinkingPolicy
{
    public function assertCanLink(
        AuthenticationMethod $method,
        bool $verified,
        bool $authenticatedOwner,
    ): void {
        if (! $verified) {
            throw new RuntimeException('An identity must be verified before it can be linked.');
        }

        if (($method === AuthenticationMethod::GOOGLE || $method === AuthenticationMethod::APPLE) && ! $authenticatedOwner) {
            throw new RuntimeException('External identities cannot be silently merged into an existing account.');
        }
    }
}
