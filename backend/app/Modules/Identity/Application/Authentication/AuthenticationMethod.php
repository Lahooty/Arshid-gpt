<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Authentication;

enum AuthenticationMethod: string
{
    case EMAIL = 'email';
    case PHONE = 'phone';
    case GOOGLE = 'google';
    case APPLE = 'apple';
}
