<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use DateTimeImmutable;
use InvalidArgumentException;

use Modules\Identity\Application\User\SidGenerator;
use Modules\Identity\Domain\Authorization\GroupCode;
use PHPUnit\Framework\TestCase;

final class SidGeneratorTest extends TestCase
{
    public function test_sid_uses_username_creation_date_group_code_hour_minute_and_random_suffix(): void
    {
        $createdAt = new DateTimeImmutable('2026-10-07 02:03:00+00:00');
        $sid = (new SidGenerator)->generate('Amir', GroupCode::OWNER, $createdAt);

        self::assertMatchesRegularExpression('/^Amir2026100710000203[A-F0-9]{12}$/', $sid);
    }

    public function test_group_change_keeps_original_creation_date_and_uses_change_time(): void
    {
        $createdAt = new DateTimeImmutable('2026-10-07 02:03:00+00:00');
        $changedAt = new DateTimeImmutable('2026-10-09 14:35:00+00:00');
        $sid = (new SidGenerator)->generate('Amir', GroupCode::SUPER_ADMIN, $createdAt, $changedAt);

        self::assertMatchesRegularExpression('/^Amir2026100710101435[A-F0-9]{12}$/', $sid);
    }

    public function test_generates_different_random_suffixes_for_same_identity_components(): void
    {
        $generator = new SidGenerator;
        $createdAt = new DateTimeImmutable('2026-10-07 02:03:00+00:00');

        $first = $generator->generate('Amir', GroupCode::OWNER, $createdAt);
        $second = $generator->generate('Amir', GroupCode::OWNER, $createdAt);

        self::assertNotSame($first, $second);
    }

    public function test_rejects_username_characters_that_make_sid_components_ambiguous(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SidGenerator)->generate('Amir.1', GroupCode::OWNER, new DateTimeImmutable('2026-10-07 02:03:00+00:00'));
    }
}
