<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Media;

enum LibraryType: string
{
    case SITE = 'site';
    case USER = 'user';

    public function storageDisk(): string
    {
        return (string) config('media.disks.'.($this === self::SITE ? 'site' : 'user'));
    }

    public function requiresOwner(): bool
    {
        return $this === self::USER;
    }
}
