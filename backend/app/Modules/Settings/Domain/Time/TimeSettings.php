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
        $wallTime = $localDateTime->format('Y-m-d H:i:s.u');
        $local = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u',
            $wallTime,
            new DateTimeZone($this->timezone),
        );

        if ($local === false) {
            throw new InvalidArgumentException('Invalid local date-time.');
        }

        return $local->setTimezone(new DateTimeZone('UTC'));
    }

    public function toLocal(DateTimeImmutable $utcDateTime): DateTimeImmutable
    {
        return $utcDateTime->setTimezone(new DateTimeZone($this->timezone));
    }
}
