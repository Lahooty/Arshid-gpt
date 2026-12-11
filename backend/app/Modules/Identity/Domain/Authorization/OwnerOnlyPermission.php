<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Authorization;

final class OwnerOnlyPermission
{
    public const SITE_TYPE_CHANGE = 'settings.site.type.change';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::SITE_TYPE_CHANGE,
        ];
    }

    public static function contains(string $permission): bool
    {
        return in_array($permission, self::all(), true);
    }
}
