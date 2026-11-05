<?php

declare(strict_types=1);

namespace Tests\Unit\EventBus;

use App\Infrastructure\EventBus\ProcessingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProcessingModeTest extends TestCase
{
    /**
     * @return array<string, array{ProcessingMode, int|null}>
     */
    public static function intervals(): array
    {
        return [
            'realtime' => [ProcessingMode::REALTIME, 0],
            'ten seconds' => [ProcessingMode::EVERY_10_SECONDS, 10],
            'thirty seconds' => [ProcessingMode::EVERY_30_SECONDS, 30],
            'one minute' => [ProcessingMode::EVERY_MINUTE, 60],
            'twenty minutes' => [ProcessingMode::EVERY_20_MINUTES, 1200],
            'manual' => [ProcessingMode::MANUAL, null],
            'never' => [ProcessingMode::NEVER, null],
        ];
    }

    #[DataProvider('intervals')]
    public function test_mode_exposes_its_exact_interval(
        ProcessingMode $mode,
        ?int $expectedSeconds,
    ): void {
        self::assertSame($expectedSeconds, $mode->intervalInSeconds());
    }

    public function test_manual_requires_an_explicit_trigger_and_is_not_automatic(): void
    {
        self::assertTrue(ProcessingMode::MANUAL->requiresExplicitTrigger());
        self::assertFalse(ProcessingMode::MANUAL->isAutomaticallyProcessed());
    }

    public function test_never_is_not_automatic_and_does_not_request_manual_trigger(): void
    {
        self::assertFalse(ProcessingMode::NEVER->isAutomaticallyProcessed());
        self::assertFalse(ProcessingMode::NEVER->requiresExplicitTrigger());
    }

    public function test_realtime_is_automatic_and_does_not_require_manual_trigger(): void
    {
        self::assertTrue(ProcessingMode::REALTIME->isAutomaticallyProcessed());
        self::assertFalse(ProcessingMode::REALTIME->requiresExplicitTrigger());
    }
}
