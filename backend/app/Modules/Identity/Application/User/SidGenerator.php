<?php

declare(strict_types=1);

namespace Modules\\Identity\\Application\\User;

use DateTimeInterface;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Identity\\Domain\\Authorization\\GroupCode;
use RuntimeException;

final class SidGenerator
{
    /**
     * Format: username + creation date (Ymd) + group code + event time (Hi) + 12 hex chars.
     * The random suffix reduces collision risk; the database UNIQUE constraint on sid
     * remains the final authority for uniqueness.
     */
    public function generateUnique(
        string $username,
        GroupCode $groupCode,
        DateTimeInterface $createdAt,
        ?DateTimeInterface $eventAt = null,
    ): string {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $sid = $this->generate($username, $groupCode, $createdAt, $eventAt);

            if (! DB::table('users')->where('sid', $sid)->exists()) {
                return $sid;
            }
        }

        throw new RuntimeException('Unable to generate a unique SID after 5 attempts.');
    }

    public function generate(
        string $username,
        GroupCode $groupCode,
        DateTimeInterface $createdAt,
        ?DateTimeInterface $eventAt = null,
    ): string {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $username) !== 1) {
            throw new \\InvalidArgumentException('SID username must contain only ASCII letters, digits, underscores, or hyphens.');
        }

        $eventAt ??= $createdAt;

        return $username
            .$createdAt->format('Ymd')
            .$groupCode->value
            .$eventAt->format('Hi')
            .strtoupper(bin2hex(random_bytes(6)));
    }
}
