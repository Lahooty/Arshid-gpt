<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Time;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Modules\Settings\Domain\Calendar\CalendarSystem;

final readonly class TimeSettings
{
    public function __construct(
        public string $timezone,
        public CalendarSystem $calendar,
        public bool $use24HourClock = true,
        public int $weekStartsOn = 1,
    ) {
        try {
            new DateTimeZone($timezone);
        } catch (\Exception $exception) {
            throw new InvalidArgumentException('Invalid IANA timezone.', 0, $exception);
        }

        if ($weekStartsOn < 0 || $weekStartsOn > 6) {
            throw new InvalidArgumentException('Week start must be between 0 and 6.');
        }
    }

    public function toUtc(DateTimeImmutable $localDateTime): DateTimeImmutable
    {
        return $localDateTime->setTimezone(new DateTimeZone('UTC'));
    }

    public function toLocal(DateTimeImmutable $utcDateTime): DateTimeImmutable
    {
        return $utcDateTime->setTimezone(new DateTimeZone($this->timezone));
    }
}
