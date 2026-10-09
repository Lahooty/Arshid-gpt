<?php

declare(strict_types=1);

namespace Modules\\Identity\\Application\\User;

use DateTimeInterface;
use Modules\\Identity\\Domain\\Authorization\\PositionCode;

final class SidGenerator
{
    /**
     * Format: username + creation date (Ymd) + position code + hour (H) + minute (i).
     * On a position change, preserve the original creation date and pass the change time
     * as $eventAt so the SID can be regenerated without rewriting the creation date.
     */
    public function generate(
        string $username,
        PositionCode $positionCode,
        DateTimeInterface $createdAt,
        ?DateTimeInterface $eventAt = null,
    ): string {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $username) !== 1) {
            throw new \\InvalidArgumentException('SID username must contain only ASCII letters, digits, underscores, or hyphens.');
        }

        $eventAt ??= $createdAt;

        return $username
            .$createdAt->format('Ymd')
            .$positionCode->value
            .$eventAt->format('Hi');
    }
}
