<?php

declare(strict_types=1);

namespace Modules\\Settings\\Domain\\Site;

enum Capability: string
{
    case PAGES = 'pages';
    case BLOG = 'blog';
    case COMMERCE = 'commerce';
    case SERVICE = 'service';
    case EDUCATION = 'education';
    case NEWS = 'news';
    case RESERVATION = 'reservation';

    public function requiresExplicitEnablement(): bool
    {
        return $this === self::RESERVATION;
    }
}
