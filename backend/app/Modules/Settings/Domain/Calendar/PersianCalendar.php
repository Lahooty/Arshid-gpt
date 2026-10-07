<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Calendar;

use InvalidArgumentException;

final class PersianCalendar
{
    private const PERSIAN_EPOCH = 1948321;

    /** @return array{0:int,1:int,2:int} */
    public static function toGregorian(int $year, int $month, int $day): array
    {
        self::validate($year, $month, $day);

        return GregorianCalendar::fromJulianDay(self::toJulianDay($year, $month, $day));
    }

    /** @return array{0:int,1:int,2:int} */
    public static function fromGregorian(int $year, int $month, int $day): array
    {
        $jdn = GregorianCalendar::toJulianDay($year, $month, $day);

        if ($jdn < self::PERSIAN_EPOCH) {
            throw new InvalidArgumentException('Gregorian date is outside the supported Persian calendar range.');
        }

        // Locate the Persian year whose first day contains the requested JDN.
        $estimatedYear = intdiv($jdn - self::PERSIAN_EPOCH, 365) + 1;
        $low = max(1, $estimatedYear - 2);
        $high = $estimatedYear + 2;

        while (self::toJulianDay($high, 1, 1) <= $jdn) {
            $high *= 2;
        }

        while ($low <= $high) {
            $year = intdiv($low + $high, 2);
            $start = self::toJulianDay($year, 1, 1);
            $next = self::toJulianDay($year + 1, 1, 1);

            if ($jdn < $start) {
                $high = $year - 1;
                continue;
            }

            if ($jdn >= $next) {
                $low = $year + 1;
                continue;
            }

            $dayOfYear = $jdn - $start + 1;
            $month = $dayOfYear <= 186
                ? intdiv($dayOfYear - 1, 31) + 1
                : intdiv($dayOfYear - 187, 30) + 7;

            $monthStart = self::toJulianDay($year, $month, 1);

            return [$year, $month, $jdn - $monthStart + 1];
        }

        throw new InvalidArgumentException('Unable to convert Gregorian date to Persian date.');
    }

    public static function isLeapYear(int $year): bool
    {
        if ($year < 1) {
            throw new InvalidArgumentException('Invalid Persian year.');
        }

        $current = self::toJulianDay($year, 1, 1);
        $next = self::toJulianDay($year + 1, 1, 1);

        return ($next - $current) === 366;
    }

    public static function daysInMonth(int $year, int $month): int
    {
        if ($year < 1 || $month < 1 || $month > 12) {
            throw new InvalidArgumentException('Invalid Persian month.');
        }

        return $month <= 6 ? 31 : ($month <= 11 ? 30 : (self::isLeapYear($year) ? 30 : 29));
    }

    private static function validate(int $year, int $month, int $day): void
    {
        if ($year < 1 || $month < 1 || $month > 12 || $day < 1 || $day > self::daysInMonth($year, $month)) {
            throw new InvalidArgumentException('Invalid Persian date.');
        }
    }

    private static function toJulianDay(int $year, int $month, int $day): int
    {
        $epBase = $year - 474;
        $epYear = 474 + self::positiveMod($epBase, 2820);

        return self::PERSIAN_EPOCH - 1
            + $day
            + ($month <= 7
                ? ($month - 1) * 31
                : ($month - 1) * 30 + 6)
            + intdiv(682 * $epYear - 110, 2816)
            + ($epYear - 1) * 365
            + intdiv($epBase, 2820) * 1029983;
    }

    private static function positiveMod(int $value, int $modulus): int
    {
        
        return (($value % $modulus) + $modulus) % $modulus;
    }
}
