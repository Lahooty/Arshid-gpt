<?php

declare(strict_types=1);

namespace Tests\Feature\EventBus;

use App\Infrastructure\EventBus\IntegrationEvent;
use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Infrastructure\EventBus\MandatoryIntegrationEvent;
use App\Infrastructure\EventBus\OutboxMessageWriter;
use App\Infrastructure\EventBus\OutboxRelay;
use App\Infrastructure\EventBus\ProcessingMode;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class OutboxRelayTest extends TestCase
{
    use RefreshDatabase;

    public function test_writer_creates_independent_replication_and_notification_deliveries(): void
    {
        $tenantId = '44444444-4444-4444-8444-444444444444';
        $occurredAt = Carbon::parse('2026-11-05 10:00:00');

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

        $event = new OutboxRelayTestIntegrationEvent($occurredAt);

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event, $tenantId));

        $deliveries = DB::table('outbox_deliveries')->orderBy('channel')->get()->keyBy('channel');

        self::assertSame('manual', $deliveries['replication']->status);
        self::assertSame('pending', $deliveries['notification']->status);
        self::assertSame(
            $occurredAt->copy()->addSeconds(10)->timestamp,
            Carbon::parse($deliveries['notification']->available_at)->timestamp,
        );
    }

    public function test_writer_applies_five_minute_delay_to_both_independent_channels(): void
    {
        $tenantId = '45454545-4545-4545-8545-454545454545';
        $occurredAt = Carbon::now();

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'tenant_id' => $tenantId,
                'event_type' => '*',
                'mode' => ProcessingMode::EVERY_5_MINUTES->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = new OutboxRelayTestIntegrationEvent($occurredAt);

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event, $tenantId));

        $deliveries = DB::table('outbox_deliveries')
            ->where('tenant_id', $tenantId)
            ->orderBy('channel')
            ->get();

        self::assertCount(2, $deliveries);

        foreach ($deliveries as $delivery) {
            self::assertSame('pending', $delivery->status);
            self::assertSame(
                $occurredAt->copy()->addMinutes(5)->timestamp,
                Carbon::parse($delivery->available_at)->timestamp,
            );
        }
    }

    public function test_writer_rejects_outbox_persistence_outside_a_transaction(): void
    {
        $event = new OutboxRelayTestIntegrationEvent(Carbon::now());
        $connection = DB::connection();

        // RefreshDatabase wraps each test in a transaction; end that wrapper
        // temporarily so this assertion exercises the writer's real guard.
        $connection->rollBack();

        try {
            try {
                app(OutboxMessageWriter::class)->record(
                    $event,
                    '88888888-8888-4888-8888-888888888888',
                );

                self::fail('Outbox persistence must require the domain transaction.');
            } catch (\LogicException $exception) {
                self::assertSame(
                    'Outbox messages must be recorded inside the domain transaction.',
                    $exception->getMessage(),
                );
            }
        } finally {
            $connection->beginTransaction();
        }

        self::assertSame(0, DB::table('outbox_messages')->count());
        self::assertSame(0, DB::table('outbox_deliveries')->count());
    }

    public function test_outbox_message_and_deliveries_roll_back_with_domain_transaction(): void
    {
        $event = new OutboxRelayTestIntegrationEvent(Carbon::now());
        $tenantId = '99999999-9999-4999-8999-999999999999';

        $caughtException = null;

        try {
            DB::transaction(function () use ($event, $tenantId): void {
                app(OutboxMessageWriter::class)->record($event, $tenantId);

                $this->throwSimulatedDomainFailure();
            });
        } catch (\RuntimeException $exception) {
            $caughtException = $exception;
        }

        self::assertInstanceOf(\RuntimeException::class, $caughtException);
        self::assertSame('Simulated domain write failure.', $caughtException->getMessage());

        self::assertSame(0, DB::table('outbox_messages')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('outbox_deliveries')->where('tenant_id', $tenantId)->count());
    }

    public function test_relay_dispatches_due_delivery_and_marks_it_published(): void
    {
        Event::fake([IntegrationEventPublished::class]);

        $deliveryId = $this->createDueDelivery();
        $published = app(OutboxRelay::class)->relay();

        self::assertSame(1, $published);
        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('status'));
        Event::assertDispatched(
            IntegrationEventPublished::class,
            fn (IntegrationEventPublished $event): bool => $event->deliveryId === $deliveryId,
        );
    }

    public function test_relay_retries_a_failed_delivery_with_backoff(): void
    {
        Event::listen(IntegrationEventPublished::class, function (): void {
            throw new \RuntimeException('Temporary adapter failure.');
        });

        $deliveryId = $this->createDueDelivery();
        $published = app(OutboxRelay::class)->relay();

        $delivery = DB::table('outbox_deliveries')->where('id', $deliveryId)->first();

        self::assertSame(0, $published);
        self::assertSame('pending', $delivery->status);
        self::assertSame(1, (int) $delivery->attempts);
        self::assertSame('Temporary adapter failure.', $delivery->last_error);
        self::assertGreaterThanOrEqual(
            now()->addSeconds(29)->timestamp,
            Carbon::parse($delivery->available_at)->timestamp,
        );
    }

    public function test_relay_moves_a_delivery_to_dead_letter_after_maximum_attempts(): void
    {
        Event::listen(IntegrationEventPublished::class, function (): void {
            throw new \RuntimeException('Permanent adapter failure.');
        });

        $deliveryId = $this->createDueDelivery();
        DB::table('outbox_deliveries')->where('id', $deliveryId)->update(['attempts' => 7]);

        $published = app(OutboxRelay::class)->relay();
        $delivery = DB::table('outbox_deliveries')->where('id', $deliveryId)->first();

        self::assertSame(0, $published);
        self::assertSame('failed', $delivery->status);
        self::assertSame(8, (int) $delivery->attempts);
        self::assertSame('Permanent adapter failure.', $delivery->last_error);
    }

    public function test_relay_recovers_stale_automatic_processing_deliveries(): void
    {
        Event::fake([IntegrationEventPublished::class]);

        $deliveryId = $this->createDueDelivery();
        DB::table('outbox_deliveries')->where('id', $deliveryId)->update([
            'status' => 'processing',
            'trigger_source' => 'automatic',
            'updated_at' => now()->subMinutes(6),
        ]);

        $published = app(OutboxRelay::class)->relay();

        self::assertSame(1, $published);
        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('status'));
        Event::assertDispatchedTimes(IntegrationEventPublished::class, 1);
    }

    public function test_automatic_outbox_relay_is_scheduled_every_ten_seconds(): void
    {
        $relayEvent = collect(Schedule::events())->first(
            fn ($event): bool => str_contains((string) $event->command, 'event-bus:relay'),
        );

        self::assertNotNull($relayEvent);
        self::assertTrue($relayEvent->isRepeatable());
        self::assertSame(
            10,
            (new \ReflectionProperty($relayEvent, 'repeatSeconds'))->getValue($relayEvent),
        );
    }

    public function test_manual_sync_only_processes_the_current_tenant_replication_queue(): void
    {
        Event::fake([IntegrationEventPublished::class]);

        $tenantId = '66666666-6666-4666-8666-666666666666';
        $otherTenantId = '77777777-7777-4777-8777-777777777777';
        $manualReplicationId = $this->createDeliveryForTenant($tenantId, 'replication', 'manual');
        $manualNotificationId = $this->createDeliveryForTenant($tenantId, 'notification', 'manual');
        $otherTenantDeliveryId = $this->createDeliveryForTenant($otherTenantId, 'replication', 'manual');

        $published = app(OutboxRelay::class)->relayManualForTenant($tenantId);

        self::assertSame(1, $published);
        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $manualReplicationId)->value('status'));
        self::assertSame('manual', DB::table('outbox_deliveries')->where('id', $manualNotificationId)->value('status'));
        self::assertSame('manual', DB::table('outbox_deliveries')->where('id', $otherTenantDeliveryId)->value('status'));
        Event::assertDispatchedTimes(IntegrationEventPublished::class, 1);
    }

    public function test_writer_is_idempotent_for_a_repeated_tenant_deduplication_key(): void
    {
        $tenantId = '46464646-4646-4646-8464-464646464646';
        $event = new OutboxRelayTestIntegrationEvent(Carbon::now());

        $firstId = DB::transaction(
            fn (): string => app(OutboxMessageWriter::class)->record($event, $tenantId),
        );
        $secondId = DB::transaction(
            fn (): string => app(OutboxMessageWriter::class)->record($event, $tenantId),
        );

        self::assertSame($firstId, $secondId);
        self::assertSame(1, DB::table('outbox_messages')->where('tenant_id', $tenantId)->count());
        self::assertSame(2, DB::table('outbox_deliveries')->where('tenant_id', $tenantId)->count());
    }

    public function test_parallel_worker_skips_a_delivery_locked_by_another_worker(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            self::markTestSkipped('SKIP LOCKED concurrency is verified against PostgreSQL.');
        }

        $defaultConnection = (string) config('database.default');
        $workerConnection = 'outbox_worker';
        config([
            "database.connections.{$workerConnection}" => config("database.connections.{$defaultConnection}"),
        ]);
        DB::purge($workerConnection);

        $worker = DB::connection($workerConnection);
        $tenantId = '50505050-5050-4050-8050-505050505050';
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        $worker->table('outbox_messages')->insert([
            'id' => $messageId,
            'tenant_id' => $tenantId,
            'event_type' => 'order.confirmed',
            'schema_version' => 1,
            'payload' => json_encode(['order_id' => 'parallel-order'], JSON_THROW_ON_ERROR),
            'occurred_at' => now()->subMinute(),
            'available_at' => now()->subMinute(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $worker->table('outbox_deliveries')->insert([
            'id' => $deliveryId,
            'outbox_message_id' => $messageId,
            'tenant_id' => $tenantId,
            'channel' => 'replication',
            'available_at' => now()->subSecond(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $default = DB::connection($defaultConnection);
        $default->beginTransaction();

        try {
            self::assertNotNull(
                $default->table('outbox_deliveries')
                    ->where('id', $deliveryId)
                    ->lock('for update')
                    ->first(),
            );

            Event::fake([IntegrationEventPublished::class]);
            DB::setDefaultConnection($workerConnection);

            self::assertSame(0, app(OutboxRelay::class)->relay());
            self::assertSame(
                'pending',
                $worker->table('outbox_deliveries')->where('id', $deliveryId)->value('status'),
            );

            DB::setDefaultConnection($defaultConnection);
            $default->rollBack();

            DB::setDefaultConnection($workerConnection);
            self::assertSame(1, app(OutboxRelay::class)->relay());
            self::assertSame(
                'published',
                $worker->table('outbox_deliveries')->where('id', $deliveryId)->value('status'),
            );
            Event::assertDispatchedTimes(IntegrationEventPublished::class, 1);
        } finally {
            DB::setDefaultConnection($defaultConnection);
            if ($default->transactionLevel() > 1) {
                $default->rollBack();
            }

            $worker->table('outbox_deliveries')->where('id', $deliveryId)->delete();
            $worker->table('outbox_messages')->where('id', $messageId)->delete();
            DB::purge($workerConnection);
        }
    }

    public function test_never_policy_suppresses_optional_deliveries_on_both_channels(): void
    {
        $tenantId = '48484848-4848-4848-8484-484848484848';

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'tenant_id' => $tenantId,
                'event_type' => '*',
                'mode' => ProcessingMode::NEVER->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = new OutboxRelayTestIntegrationEvent(Carbon::now());

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event, $tenantId));

        $deliveries = DB::table('outbox_deliveries')
            ->where('tenant_id', $tenantId)
            ->orderBy('channel')
            ->get();

        self::assertCount(2, $deliveries);
        self::assertSame(['suppressed', 'suppressed'], $deliveries->pluck('status')->all());
    }

    public function test_immediate_relay_outage_does_not_unwind_committed_domain_transaction(): void
    {
        $tenantId = '51515151-5151-4151-8151-515151515151';
        $connection = DB::connection();
        $connection->rollBack();
        $failRelay = true;

        DB::listen(static function ($query) use (&$failRelay): void {
            if (! is_object($query) || ! property_exists($query, 'sql')) {
                return;
            }
            $sql = strtolower(ltrim((string) $query->sql));
            if ($failRelay && str_starts_with($sql, 'select') && str_contains($sql, 'outbox_deliveries')) {
                $failRelay = false;
                throw new \RuntimeException('Temporary outbox database outage.');
            }
        });

        try {
            try {
                DB::transaction(fn () => app(OutboxMessageWriter::class)->record(
                    new OutboxRelayTestMandatoryIntegrationEvent(Carbon::now()),
                    $tenantId,
                ));
                self::fail('The relay outage should be reported after the domain transaction commits.');
            } catch (RuntimeException $exception) {
                self::assertSame('Temporary outbox database outage.', $exception->getMessage());
            }

            self::assertDatabaseCount('outbox_messages', 1);
            self::assertSame(
                ['pending', 'pending'],
                DB::table('outbox_deliveries')
                    ->where('tenant_id', $tenantId)
                    ->orderBy('channel')
                    ->pluck('status')
                    ->all(),
            );
        } finally {
            $connection->beginTransaction();
        }
    }

    public function test_mandatory_events_bypass_never_policy_for_both_channels(): void
    {
        $tenantId = '49494949-4949-4949-8494-494949494949';

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'tenant_id' => $tenantId,
                'event_type' => '*',
                'mode' => ProcessingMode::NEVER->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = new OutboxRelayTestMandatoryIntegrationEvent(Carbon::now());

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event, $tenantId));

        $deliveries = DB::table('outbox_deliveries')
            ->where('tenant_id', $tenantId)
            ->orderBy('channel')
            ->get();

        self::assertCount(2, $deliveries);
        self::assertSame(['published', 'published'], $deliveries->pluck('status')->all());
        self::assertTrue($deliveries->every(fn ($delivery): bool => $delivery->published_at !== null));
    }

    private function throwSimulatedDomainFailure(): void
    {
        throw new \RuntimeException('Simulated domain write failure.');
    }

    private function createDeliveryForTenant(string $tenantId, string $channel, string $status): string
    {
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'id' => $messageId,
            'tenant_id' => $tenantId,
            'event_type' => 'order.confirmed',
            'schema_version' => 1,
            'payload' => json_encode(['order_id' => 'manual-order'], JSON_THROW_ON_ERROR),
            'occurred_at' => now()->subMinute(),
            'available_at' => now()->subMinute(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outbox_deliveries')->insert([
            'id' => $deliveryId,
            'outbox_message_id' => $messageId,
            'tenant_id' => $tenantId,
            'channel' => $channel,
            'available_at' => now()->subSecond(),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $deliveryId;
    }

    private function createDueDelivery(): string
    {
        $tenantId = '55555555-5555-4555-8555-555555555555';
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'id' => $messageId,
            'tenant_id' => $tenantId,
            'event_type' => 'order.confirmed',
            'schema_version' => 1,
            'payload' => json_encode(['order_id' => 'order-2'], JSON_THROW_ON_ERROR),
            'occurred_at' => now()->subMinute(),
            'available_at' => now()->subMinute(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outbox_deliveries')->insert([
            'id' => $deliveryId,
            'outbox_message_id' => $messageId,
            'tenant_id' => $tenantId,
            'channel' => 'replication',
            'available_at' => now()->subSecond(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $deliveryId;
    }
}

final class OutboxRelayTestIntegrationEvent implements IntegrationEvent
{
    private readonly Carbon $time;

    public function __construct(Carbon $time)
    {
        $this->time = $time;
    }

    public function eventType(): string
    {
        return 'order.confirmed';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['order_id' => 'order-1'];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromMutable($this->time);
    }

    public function deduplicationKey(): string
    {
        return 'order.confirmed:order-1';
    }

    public function correlationId(): ?string
    {
        return null;
    }

    public function causationId(): ?string
    {
        return null;
    }
}

final class OutboxRelayTestMandatoryIntegrationEvent implements MandatoryIntegrationEvent
{
    private readonly Carbon $time;

    public function __construct(Carbon $time)
    {
        $this->time = $time;
    }

    public function eventType(): string
    {
        return 'security.account.locked';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['account_id' => 'mandatory-account'];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromMutable($this->time);
    }

    public function deduplicationKey(): string
    {
        return 'security.account.locked:mandatory-account';
    }

    public function correlationId(): ?string
    {
        return null;
    }

    public function causationId(): ?string
    {
        return null;
    }
}
