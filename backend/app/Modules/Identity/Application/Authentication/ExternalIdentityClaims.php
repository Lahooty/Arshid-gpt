<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

final readonly class ExternalIdentityClaims
{
    public function __construct(
        public ExternalIdentityProvider $provider,
        public string $subject,
        public ?string $email,
        public ?string $name,
    ) {
    }
}
