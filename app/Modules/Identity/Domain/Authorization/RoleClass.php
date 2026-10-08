<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Authorization;

enum RoleClass: string
{
    case OWNER = 'owner';
    case ADMIN = 'admin';
    case MANAGER = 'manager';
    case OPERATOR = 'operator';
    case VIEWER = 'viewer';
    case CUSTOM = 'custom';
}
