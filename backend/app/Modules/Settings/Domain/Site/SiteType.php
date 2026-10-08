<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Site;

enum SiteType: string
{
    case PERSONAL = 'personal';
    case CORPORATE = 'corporate';
    case NEWS = 'news';
    case INFORMATIONAL = 'informational';
    case EDUCATION = 'education';
    case COMMERCE = 'commerce';
    case SERVICE = 'service';
    case RESERVATION = 'reservation';
}
