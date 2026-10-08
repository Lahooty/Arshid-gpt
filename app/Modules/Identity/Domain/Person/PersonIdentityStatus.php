<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Person;

enum PersonIdentityStatus: string
{
    case UNVERIFIED = 'unverified';
    case VERIFIED = 'verified';
    case REVOKED = 'revoked';
}
