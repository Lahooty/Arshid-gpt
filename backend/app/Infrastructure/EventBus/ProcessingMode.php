<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

enum ProcessingMode: string
{
    case REALTIME = 'realtime';
    case EVERY_10_SECONDS = '10_seconds';
    case EVERY_30_SECONDS = '30_seconds';
    case EVERY_MINUTE = '1_minute';
    case EVERY_20_MINUTES = '20_minutes';
    case MANUAL = 'manual';
    case NEVER = 'never';

    public function intervalInSeconds(): ?int
    {
        return match ($this) {
            self::REALTIME => 0,
            self::EVERY_10_SECONDS => 10,
            self::EVERY_30_SECONDS => 30,
            self::EVERY_MINUTE => 60,
            self::EVERY_20_MINUTES => 1200,
            self::MANUAL, self::NEVER => null,
        };
    }

    public function isAutomaticallyProcessed(): bool
    {
        return ! in_array($this, [self::MANUAL, self::NEVER], true);
    }

    public function requiresExplicitTrigger(): bool
    {
        return $this === self::MANUAL;
    }
}
