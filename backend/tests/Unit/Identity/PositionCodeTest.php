<?php

declare(strict_types=1);

use Modules\Identity\Domain\Authorization\PositionCode;
use PHPUnit\Framework\TestCase;

final class PositionCodeTest extends TestCase
{
    public function test_position_codes_are_unique_and_use_ten_point_steps(): void
    {
        $codes = array_map(
            static fn (PositionCode $position): int => (int) $position->value,
            PositionCode::cases(),
        );

        self::assertCount(count(array_unique($codes)), $codes);
        self::assertSame($codes, array_values(array_unique($codes)));
        foreach ($codes as $code) {
            self::assertSame(0, $code % 10);
        }
        $sortedCodes = $codes;
        sort($sortedCodes);
        self::assertSame($sortedCodes, $codes);
        foreach (array_slice($codes, 1) as $index => $code) {
            self::assertSame(10, $code - $codes[$index]);
        }
        self::assertContains(1000, $codes);
        self::assertContains(1010, $codes);
        self::assertContains(1290, $codes);
        self::assertSame('Owner', PositionCode::OWNER->label());
        self::assertSame('Senior Writer / Content Manager', PositionCode::SENIOR_WRITER_CONTENT_MANAGER->label());
        self::assertSame('Class Scheduling and Management', PositionCode::CLASS_MANAGER->label());
    }

    public function test_1170_is_used_and_no_code_is_reserved(): void
    {
        $codes = array_map(
            static fn (PositionCode $position): string => $position->value,
            PositionCode::cases(),
        );

        self::assertContains('1170', $codes);
        self::assertCount(30, $codes);
    }
}
