<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Calendar;

use InvalidArgumentException;

final class PersianCalendar
{
    /** @var list<int> */
    private const BREAKS = [
        -61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181,
        1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178,
    ];

    /** @return array{0:int,1:int,2:int} */
    public static function toGregorian(int $year, int $month, int $day): array
    {
        self::validate($year, $month, $day);

        $calibration = self::jalaliYear($year);
        $start = GregorianCalendar::toJulianDay($calibration['gy'], 3, $calibration['march']);
        $offset = $month <= 7
            ? ($month - 1) * 31 + ($day - 1)
            : 186 + ($month - 7) * 30 + ($day - 1);

        return GregorianCalendar::fromJulianDay($start + $offset);
    }

    /** @return array{0:int,1:int,2:int} */
    public static function fromGregorian(int $year, int $month, int $day): array
    {
        $jdn = GregorianCalendar::toJulianDay($year, $month, $day);
        $persianYear = $year - 621;
        $calibration = self::jalaliYear($persianYear);
        $start = GregorianCalendar::toJulianDay($calibration['gy'], 3, $calibration['march']);

        if ($jdn < $start) {
            $persianYear--;
            $calibration = self::jalaliYear($persianYear);
            $start = GregorianCalendar::toJulianDay($calibration['gy'], 3, $calibration['march']);
        }

        $dayOfYear = $jdn - $start;

        if ($dayOfYear <= 185) {
            $month = intdiv($dayOfYear, 31) + 1;
            $day = ($dayOfYear % 31) + 1;
        } else {
            $remaining = $dayOfYear - 186;
            $month = intdiv($remaining, 30) + 7;
            $day = ($remaining % 30) + 1;
        }

        return [$persianYear, $month, $day];
    }

    public static function isLeapYear(int $year): bool
    {
        self::assertSupportedYear($year);

        return self::jalaliYear($year)['leap'] === 0;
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

    /** @return array{leap:int,gy:int,march:int} */
    private static function jalaliYear(int $year): array
    {
        self::assertSupportedYear($year);

        $breaks = self::BREAKS;
        $gy = $year + 621;
        $leapJ = -14;
        $jp = $breaks[0];
        $jump = 0;

        foreach (array_slice($breaks, 1) as $jm) {
            $jump = $jm - $jp;

            if ($year < $jm) {
                break;
            }

            $leapJ += intdiv($jump, 33) * 8 + intdiv($jump % 33, 4);
            $jp = $jm;
        }

        $n = $year - $jp;
        $leapJ += intdiv($n, 33) * 8 + intdiv(($n % 33) + 3, 4);

        if ($jump % 33 === 4 && $jump - $n === 4) {
            $leapJ++;
        }

        $leapG = intdiv($gy, 4) - intdiv((intdiv($gy, 100) + 1) * 3, 4) - 150;
        $march = 20 + $leapJ - $leapG;

        if ($jump - $n < 6) {
            $n = $n - $jump + intdiv($jump + 4, 33) * 33;
        }

        $leap = ((($n + 1) % 33) - 1) % 4;

        if ($leap === -1) {
            $leap = 4;
        }

        return ['leap' => $leap, 'gy' => $gy, 'march' => $march];
    }

    private static function assertSupportedYear(int $year): void
    {
        if ($year < 1 || $year >= self::BREAKS[array_key_last(self::BREAKS)]) {
            throw new InvalidArgumentException('Persian year is outside the supported calendar range.');
        }
    }
}
