<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Calendar;

use InvalidArgumentException;

final class PersianCalendar
{
    /** @return array{0:int,1:int,2:int} */
    public static function toGregorian(int $year, int $month, int $day): array
    {
        self::validate($year, $month, $day);
        $epBase = $year - ($year >= 0 ? 474 : 473);
        $epYear = 474 + self::positiveMod($epBase, 2820);
        $days = $day
            + ($month <= 7 ? ($month - 1) * 31 : ($month - 1) * 30 + 6)
            + intdiv(682 * $epYear - 110, 2816)
            + ($epYear - 1) * 365
            + intdiv($epBase, 2820) * 1029983
            + 1948321 - 1;

        return self::julianDayToGregorian($days);
    }

    /** @return array{0:int,1:int,2:int} */
    public static function fromGregorian(int $year, int $month, int $day): array
    {
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            throw new InvalidArgumentException('Invalid Gregorian date.');
        }

        $jdn = self::gregorianToJulianDay($year, $month, $day);
        $depoch = $jdn - 1948321;
        $cycle = intdiv($depoch, 1029983);
        $cyear = $depoch % 1029983;
        $ycycle = $cyear === 1029982 ? 2820 : intdiv(2816 * $cyear + 1031337, 1028522);
        $persianYear = 979 + 2820 * $cycle + $ycycle;
        $yearStart = self::gregorianToJulianDay(...self::toGregorian($persianYear, 1, 1));
        $dayOfYear = $jdn - $yearStart + 1;
        $persianMonth = $dayOfYear <= 186
            ? intdiv($dayOfYear - 1, 31) + 1
            : intdiv($dayOfYear - 187, 30) + 7;
        $monthStart = self::gregorianToJulianDay(...self::toGregorian($persianYear, $persianMonth, 1));

        return [$persianYear, $persianMonth, $jdn - $monthStart + 1];
    }

    public static function isLeapYear(int $year): bool
    {
        if ($year < 1) {
            throw new InvalidArgumentException('Invalid Persian year.');
        }

        $epBase = $year - 474;
        $epYear = 474 + self::positiveMod($epBase, 2820);

        return self::positiveMod(682 * $epYear, 2816) < 682;
    }

    private static function validate(int $year, int $month, int $day): void
    {
        if ($year < 1 || $month < 1 || $month > 12 || $day < 1) {
            throw new InvalidArgumentException('Invalid Persian date.');
        }

        $maxDay = $month <= 6 ? 31 : ($month <= 11 ? 30 : (self::isLeapYear($year) ? 30 : 29));

        if ($day > $maxDay) {
            throw new InvalidArgumentException('Invalid Persian date.');
        }
    }

    private static function positiveMod(int $value, int $modulus): int
    {
        return (($value % $modulus) + $modulus) % $modulus;
    }

    private static function gregorianToJulianDay(int $year, int $month, int $day): int
    {
        $a = intdiv(14 - $month, 12);
        $y = $year + 4800 - $a;
        $m = $month + 12 * $a - 3;

        return $day + intdiv(153 * $m + 2, 5) + 365 * $y + intdiv($y, 4) - intdiv($y, 100) + intdiv($y, 400) - 32045;
    }

    /** @return array{0:int,1:int,2:int} */
    private static function julianDayToGregorian(int $jdn): array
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
}
