<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Time;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ScheduledAt
{
    public function __construct(public DateTimeImmutable $utc) {}

    public static function fromLocal(DateTimeImmutable $local, string $timezone): self
    {
        try {
            $zone = new DateTimeZone($timezone);
        } catch (\Exception $exception) {
            throw new InvalidArgumentException('Invalid IANA timezone.', 0, $exception);
        }

        $wallTime = $local->format('Y-m-d H:i:s.u');
        $interpreted = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $wallTime, $zone);

        if ($interpreted === false) {
            throw new InvalidArgumentException('Invalid local scheduled date-time.');
        }

        return new self($interpreted->setTimezone(new DateTimeZone('UTC')));
    }

    public function toLocal(string $timezone): DateTimeImmutable
    {
        return $this->utc->setTimezone(new DateTimeZone($timezone));
    }
}
