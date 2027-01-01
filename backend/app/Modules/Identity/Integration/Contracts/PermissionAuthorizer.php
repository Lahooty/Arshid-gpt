<?php

declare(strict_types=1);

namespace Modules\Identity\Integration\Contracts;

interface PermissionAuthorizer
{
    public function allows(int $userId, string $permission): bool;
}
