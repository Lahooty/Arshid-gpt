<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

enum ExternalIdentityProvider: string
{
    case GOOGLE = 'google';
    case APPLE = 'apple';
}
