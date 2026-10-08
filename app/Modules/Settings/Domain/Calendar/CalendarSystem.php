<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Calendar;

enum CalendarSystem: string
{
    case Gregorian = 'gregorian';
    case Persian = 'persian';
}
