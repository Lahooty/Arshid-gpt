<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Settings\Domain\Calendar\CalendarSystem;
use Modules\Settings\Domain\Calendar\GregorianCalendar;
use Modules\Settings\Domain\Calendar\PersianCalendar;
use Modules\Settings\Domain\Time\ScheduledAt;
use Modules\Settings\Domain\Time\TimeSettings;
use PHPUnit\Framework\TestCase;

final class SettingsFoundationTest extends TestCase
{
    public function test_time_settings_validate_timezone_and_localize_utc(): void
    {
        $settings = new TimeSettings('Asia/Tehran', CalendarSystem::Persian, true, 6);
        $utc = new DateTimeImmutable('2026-10-07 06:00:00+00:00');

        self::assertSame('2026-10-07 09:30:00+03:30', $settings->toLocal($utc)->format('Y-m-d H:i:sP'));
        self::assertSame('persian', $settings->calendar->value);
    }

    public function test_scheduled_at_normalizes_local_time_to_utc(): void
    {
        $scheduled = ScheduledAt::fromLocal(new DateTimeImmutable('2026-10-07 10:30:00'), 'Asia/Tehran');

        self::assertSame('2026-10-07 07:00:00+00:00', $scheduled->utc->format('Y-m-d H:i:sP'));
        self::assertSame('2026-10-07 10:30:00+03:30', $scheduled->toLocal('Asia/Tehran')->format('Y-m-d H:i:sP'));
    }

    public function test_persian_calendar_round_trip_for_known_dates(): void
    {
        self::assertSame([2026, 10, 7], PersianCalendar::toGregorian(1405, 7, 15));
        self::assertSame([1405, 7, 15], PersianCalendar::fromGregorian(2026, 10, 7));

        self::assertSame([2024, 3, 20], PersianCalendar::toGregorian(1403, 1, 1));
        self::assertSame([1403, 12, 30], PersianCalendar::fromGregorian(2025, 3, 20));
        self::assertSame([1404, 1, 1], PersianCalendar::fromGregorian(2025, 3, 21));
    }

    public function test_persian_calendar_validates_month_lengths(): void
    {
        self::assertSame(30, PersianCalendar::daysInMonth(1403, 12));
        self::assertSame(29, PersianCalendar::daysInMonth(1404, 12));

        $this->expectException(InvalidArgumentException::class);
        PersianCalendar::toGregorian(1404, 12, 30);
    }

    public function test_gregorian_calendar_handles_leap_years_and_month_lengths(): void
    {
        self::assertTrue(GregorianCalendar::isLeapYear(2024));
        self::assertFalse(GregorianCalendar::isLeapYear(1900));
        self::assertTrue(GregorianCalendar::isLeapYear(2000));
        self::assertSame(29, GregorianCalendar::daysInMonth(2024, 2));
        self::assertSame(28, GregorianCalendar::daysInMonth(2025, 2));

        self::assertSame([2026, 10, 7], GregorianCalendar::fromJulianDay(
            GregorianCalendar::toJulianDay(2026, 10, 7)
        ));
    }
}
