<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Media;

enum LibraryType: string
{
    case SITE = 'site';
    case USER = 'user';

    public function disk(): string
    {
        return (string) config($this === self::SITE ? 'media.disks.site' : 'media.disks.user', $this === self::SITE ? 'media-site' : 'media-user');
    }

    public function routePrefix(): string
    {
        return $this === self::SITE ? 'site-media' : 'user-media';
    }
}
