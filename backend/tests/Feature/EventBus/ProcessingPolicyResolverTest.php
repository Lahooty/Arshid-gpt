<?php

declare(strict_types=1);

namespace Tests\Feature\EventBus;

use App\Infrastructure\EventBus\ProcessingMode;
use App\Infrastructure\EventBus\ProcessingPolicyResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ProcessingPolicyResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_replication_and_notification_policies_are_independent(): void
    {

        DB::table('replication_policies')->insert([
            'event_type' => '*',
            'mode' => ProcessingMode::MANUAL->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notification_delivery_policies')->insert([
            'event_type' => '*',
            'mode' => ProcessingMode::EVERY_10_SECONDS->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resolver = new ProcessingPolicyResolver;

        self::assertSame(ProcessingMode::MANUAL, $resolver->replicationMode('order.confirmed'));
        self::assertSame(ProcessingMode::EVERY_10_SECONDS, $resolver->notificationMode('order.confirmed'));
    }

    public function test_each_approved_mode_is_resolved_for_both_policy_categories(): void
    {
        $resolver = new ProcessingPolicyResolver;

        foreach (ProcessingMode::cases() as $mode) {
            DB::table('replication_policies')->delete();
            DB::table('notification_delivery_policies')->delete();

            foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
                DB::table($table)->insert([
                    'event_type' => '*',
                    'mode' => $mode->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            self::assertSame($mode, $resolver->replicationMode('order.confirmed'));
            self::assertSame($mode, $resolver->notificationMode('order.confirmed'));
        }
    }

    public function test_event_specific_policy_overrides_account_default(): void
    {

        DB::table('replication_policies')->insert([
            [
                'event_type' => '*',
                'mode' => ProcessingMode::EVERY_5_MINUTES->value,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'event_type' => 'inventory.stock.changed',
                'mode' => ProcessingMode::REALTIME->value,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $resolver = new ProcessingPolicyResolver;

        self::assertSame(
            ProcessingMode::REALTIME,
            $resolver->replicationMode('inventory.stock.changed'),
        );
        self::assertSame(
            ProcessingMode::EVERY_5_MINUTES,
            $resolver->replicationMode('order.confirmed'),
        );
    }

    public function test_missing_policy_defaults_to_realtime(): void
    {
        $resolver = new ProcessingPolicyResolver;

        self::assertSame(
            ProcessingMode::REALTIME,
            $resolver->replicationMode('order.confirmed'),
        );
    }
}
