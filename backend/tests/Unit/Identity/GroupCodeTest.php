<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use Modules\Identity\Domain\Authorization\GroupCode;
use PHPUnit\Framework\TestCase;

final class GroupCodeTest extends TestCase
{
    public function test_group_codes_are_unique_and_use_ten_point_steps(): void
    {
        $codes = array_map(
            static fn (GroupCode $group): int => (int) $group->value,
            GroupCode::cases(),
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
        self::assertContains(1300, $codes);
        self::assertSame('Owner', GroupCode::OWNER->label());
        self::assertSame('Senior Writer / Content Manager', GroupCode::SENIOR_WRITER_CONTENT_MANAGER->label());
        self::assertSame('Class Scheduling and Management', GroupCode::CLASS_MANAGER->label());
    }

    public function test_1170_and_1300_are_used_and_no_code_is_reserved(): void
    {
        $codes = array_map(
            static fn (GroupCode $group): string => $group->value,
            GroupCode::cases(),
        );

        self::assertContains('1170', $codes);
        self::assertCount(31, $codes);
    }
}
