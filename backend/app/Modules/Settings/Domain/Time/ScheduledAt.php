<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Time;

use DateTimeImmutable;
use DateTimeZone;

final readonly class ScheduledAt
{
    public function __construct(public DateTimeImmutable $utc) {}

    public static function fromLocal(DateTimeImmutable $local, string $timezone): self
    {
        $zone = new DateTimeZone($timezone);

        return new self($local->setTimezone($zone)->setTimezone(new DateTimeZone('UTC')));
    }

    public function toLocal(string $timezone): DateTimeImmutable
    {
        return $this->utc->setTimezone(new DateTimeZone($timezone));
    }
}
