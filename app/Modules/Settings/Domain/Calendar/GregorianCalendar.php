<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Calendar;

use InvalidArgumentException;

final class GregorianCalendar
{
    /** @return array{0:int,1:int,2:int} */
    public static function fromJulianDay(int $jdn): array
    {
        $a = $jdn + 32044;
        $b = intdiv(4 * $a + 3, 146097);
        $c = $a - intdiv(146097 * $b, 4);
        $d = intdiv(4 * $c + 3, 1461);
        $e = $c - intdiv(1461 * $d, 4);
        $m = intdiv(5 * $e + 2, 153);

        return [
            100 * $b + $d - 4800 + intdiv($m, 10),
            $m + 3 - 12 * intdiv($m, 10),
            $e - intdiv(153 * $m + 2, 5) + 1,
        ];
    }

    public static function toJulianDay(int $year, int $month, int $day): int
    {
        self::validate($year, $month, $day);

        $a = intdiv(14 - $month, 12);
        $adjustedYear = $year + 4800 - $a;
        $adjustedMonth = $month + 12 * $a - 3;

        return $day
            + intdiv(153 * $adjustedMonth + 2, 5)
            + 365 * $adjustedYear
            + intdiv($adjustedYear, 4)
            - intdiv($adjustedYear, 100)
            + intdiv($adjustedYear, 400)
            - 32045;
    }

    public static function isLeapYear(int $year): bool
    {
        if ($year < 1) {
            throw new InvalidArgumentException('Invalid Gregorian year.');
        }

        return $year % 400 === 0 || ($year % 4 === 0 && $year % 100 !== 0);
    }

    public static function daysInMonth(int $year, int $month): int
    {
        if ($year < 1 || $month < 1 || $month > 12) {
            throw new InvalidArgumentException('Invalid Gregorian month.');
        }

        return match ($month) {
            2 => self::isLeapYear($year) ? 29 : 28,
            4, 6, 9, 11 => 30,
            default => 31,
        };
    }

    private static function validate(int $year, int $month, int $day): void
    {
        if ($year < 1 || $month < 1 || $month > 12 || $day < 1 || $day > self::daysInMonth($year, $month)) {
            throw new InvalidArgumentException('Invalid Gregorian date.');
        }
    }
}
