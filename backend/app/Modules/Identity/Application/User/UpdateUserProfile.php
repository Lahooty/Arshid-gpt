<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;

final class UpdateUserProfile
{
    public function execute(User $user, string $name): User
    {
        $name = trim($name);

        if ($name === '') {
            throw new \InvalidArgumentException('User name is required.');
        }

        $user->forceFill(['name' => $name])->save();

        return $user->refresh();
    }
}
