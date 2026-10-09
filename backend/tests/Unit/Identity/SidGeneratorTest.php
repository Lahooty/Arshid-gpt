<?php

declare(strict_types=1);

use Modules\\Identity\\Application\\User\\SidGenerator;
use Modules\\Identity\\Domain\\Authorization\\PositionCode;
use PHPUnit\\Framework\\TestCase;

final class SidGeneratorTest extends TestCase
{
    public function test_sid_uses_username_creation_date_position_code_then_hour_and_minute(): void
    {
        $createdAt = new DateTimeImmutable('2026-10-07 02:03:00+00:00');

        self::assertSame(
            'Amir2026100710000203',
            (new SidGenerator())->generate('Amir', PositionCode::OWNER, $createdAt),
        );
    }

    public function test_position_change_keeps_original_creation_date_and_uses_change_time(): void
    {
        $createdAt = new DateTimeImmutable('2026-10-07 02:03:00+00:00');
        $changedAt = new DateTimeImmutable('2026-10-09 14:35:00+00:00');

        self::assertSame(
            'Amir2026100710101435',
            (new SidGenerator())->generate('Amir', PositionCode::SUPER_ADMIN, $createdAt, $changedAt),
        );
    }

    public function test_rejects_username_characters_that_make_sid_components_ambiguous(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SidGenerator())->generate('Amir.1', PositionCode::OWNER, new DateTimeImmutable('2026-10-07 02:03:00+00:00'));
    }
}
