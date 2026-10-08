<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Person;

enum PersonIdentityType: string
{
    case EMAIL = 'email';
    case PHONE = 'phone';
    case GOOGLE = 'google';
    case APPLE = 'apple';
}
