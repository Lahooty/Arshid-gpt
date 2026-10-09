<?php

declare(strict_types=1);

namespace Modules\\Settings\\Domain\\Site;

enum SiteType: string
{
    case PERSONAL = 'personal';
    case CORPORATE = 'corporate';
    case COMMERCE = 'commerce';
    case SERVICE = 'service';
    case EDUCATION = 'education';
    case NEWS = 'news';

    /** @return list<Capability> */
    public function capabilities(): array
    {
        return match ($this) {
            self::PERSONAL, self::CORPORATE => [
                Capability::PAGES,
                Capability::BLOG,
            ],
            self::COMMERCE => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::COMMERCE,
            ],
            self::SERVICE => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::SERVICE,
            ],
            self::EDUCATION => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::EDUCATION,
            ],
            self::NEWS => [
                Capability::PAGES,
                Capability::BLOG,
                Capability::NEWS,
            ],
        };
    }
}
