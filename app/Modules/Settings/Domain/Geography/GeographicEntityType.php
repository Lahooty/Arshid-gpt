<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Geography;

enum GeographicEntityType: string
{
    case COUNTRY = 'country';
    case REGION = 'region';
    case DEPENDENT_TERRITORY = 'dependent_territory';
}
