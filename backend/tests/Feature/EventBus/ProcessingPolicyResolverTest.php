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
        $tenantId = '11111111-1111-4111-8111-111111111111';

        DB::table('replication_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => ProcessingMode::MANUAL->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notification_delivery_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => ProcessingMode::EVERY_10_SECONDS->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $resolver = new ProcessingPolicyResolver();

        self::assertSame(ProcessingMode::MANUAL, $resolver->replicationMode($tenantId, 'order.confirmed'));
        self::assertSame(ProcessingMode::EVERY_10_SECONDS, $resolver->notificationMode($tenantId, 'order.confirmed'));
    }

    public function test_event_specific_policy_overrides_account_default(): void
    {
        $tenantId = '22222222-2222-4222-8222-222222222222';

        DB::table('replication_policies')->insert([
            [
                'tenant_id' => $tenantId,
                'event_type' => '*',
                'mode' => ProcessingMode::EVERY_20_MINUTES->value,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenantId,
                'event_type' => 'inventory.stock.changed',
                'mode' => ProcessingMode::REALTIME->value,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $resolver = new ProcessingPolicyResolver();

        self::assertSame(
            ProcessingMode::REALTIME,
            $resolver->replicationMode($tenantId, 'inventory.stock.changed'),
        );
        self::assertSame(
            ProcessingMode::EVERY_20_MINUTES,
            $resolver->replicationMode($tenantId, 'order.confirmed'),
        );
    }

    public function test_missing_policy_defaults_to_realtime(): void
    {
        $resolver = new ProcessingPolicyResolver();

        self::assertSame(
            ProcessingMode::REALTIME,
            $resolver->replicationMode('33333333-3333-4333-8333-333333333333', 'order.confirmed'),
        );
    }
}
