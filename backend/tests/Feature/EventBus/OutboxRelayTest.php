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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OutboxRelayTest extends TestCase
{
    use RefreshDatabase;

    public function test_writer_creates_independent_replication_and_notification_deliveries(): void
    {
        Event::fake([IntegrationEventPublished::class]);
        $occurredAt = Carbon::parse('2026-11-05 10:00:00');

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

        $event = new OutboxRelayTestIntegrationEvent($occurredAt);

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event));

        $deliveries = DB::table('outbox_deliveries')->orderBy('channel')->get()->keyBy('channel');

        self::assertSame('manual', $deliveries['replication']->status);
        self::assertSame('pending', $deliveries['notification']->status);
        self::assertSame('pending', DB::table('outbox_messages')->value('status'));
        self::assertSame(
            $occurredAt->copy()->addSeconds(10)->timestamp,
            Carbon::parse($deliveries['notification']->available_at)->timestamp,
        );

        self::assertSame(1, app(OutboxRelay::class)->relay());
        self::assertSame('pending', DB::table('outbox_messages')->value('status'));

        self::assertSame(1, app(OutboxRelay::class)->relayManualReplication());
        $message = DB::table('outbox_messages')->first();
        self::assertSame('published', $message->status);
        self::assertSame(2, (int) $message->attempts);
        self::assertNotNull($message->published_at);
    }

    public function test_writer_applies_five_minute_delay_to_both_independent_channels(): void
    {
        $occurredAt = Carbon::now();

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'event_type' => '*',
                'mode' => ProcessingMode::EVERY_5_MINUTES->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = new OutboxRelayTestIntegrationEvent($occurredAt);

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event));

        $deliveries = DB::table('outbox_deliveries')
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
                app(OutboxMessageWriter::class)->record($event);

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

        $caughtException = null;

        try {
            DB::transaction(function () use ($event): void {
                app(OutboxMessageWriter::class)->record($event);

                $this->throwSimulatedDomainFailure();
            });
        } catch (\RuntimeException $exception) {
            $caughtException = $exception;
        }

        self::assertInstanceOf(\RuntimeException::class, $caughtException);
        self::assertSame('Simulated domain write failure.', $caughtException->getMessage());

        self::assertSame(0, DB::table('outbox_messages')->count());
        self::assertSame(0, DB::table('outbox_deliveries')->count());
    }

    public function test_relay_dispatches_due_delivery_and_marks_it_published(): void
    {
        Event::fake([IntegrationEventPublished::class]);

        $correlationId = (string) Str::uuid();
        $causationId = (string) Str::uuid();
        $deliveryId = $this->createDueDelivery($correlationId, $causationId);
        $published = app(OutboxRelay::class)->relay();

        self::assertSame(1, $published);
        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('status'));
        $message = DB::table('outbox_messages')
            ->where('id', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('outbox_message_id'))
            ->first();
        self::assertSame('published', $message->status);
        self::assertSame(1, (int) $message->attempts);
        self::assertNotNull($message->published_at);
        self::assertNull($message->last_error);
        Event::assertDispatched(
            IntegrationEventPublished::class,
            fn (IntegrationEventPublished $event): bool => $event->deliveryId === $deliveryId
                && $event->correlationId === $correlationId
                && $event->causationId === $causationId,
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
        $message = DB::table('outbox_messages')
            ->where('id', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('outbox_message_id'))
            ->first();
        self::assertSame('pending', $message->status);
        self::assertSame(1, (int) $message->attempts);
        self::assertSame('Temporary adapter failure.', $message->last_error);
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
        $message = DB::table('outbox_messages')
            ->where('id', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('outbox_message_id'))
            ->first();
        self::assertSame('failed', $message->status);
        self::assertSame(8, (int) $message->attempts);
        self::assertSame('Permanent adapter failure.', $message->last_error);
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

    public function test_manual_sync_only_processes_manual_replication_deliveries(): void
    {
        Event::fake([IntegrationEventPublished::class]);
        $manualReplicationId = $this->createDelivery('replication', 'manual');
        $manualNotificationId = $this->createDelivery('notification', 'manual');
        $secondReplicationId = $this->createDelivery('replication', 'manual');

        $published = app(OutboxRelay::class)->relayManualReplication();

        self::assertSame(2, $published);
        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $manualReplicationId)->value('status'));
        self::assertSame('manual', DB::table('outbox_deliveries')->where('id', $manualNotificationId)->value('status'));
        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $secondReplicationId)->value('status'));
        Event::assertDispatchedTimes(IntegrationEventPublished::class, 2);
    }

    public function test_writer_is_idempotent_for_a_repeated_deduplication_key(): void
    {
        $event = new OutboxRelayTestIntegrationEvent(Carbon::now());

        $firstId = DB::transaction(
            fn (): string => app(OutboxMessageWriter::class)->record($event),
        );
        $secondId = DB::transaction(
            fn (): string => app(OutboxMessageWriter::class)->record($event),
        );

        self::assertSame($firstId, $secondId);
        self::assertSame(1, DB::table('outbox_messages')->count());
        self::assertSame(2, DB::table('outbox_deliveries')->count());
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
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        $worker->table('outbox_messages')->insert([
            'id' => $messageId,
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

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'event_type' => '*',
                'mode' => ProcessingMode::NEVER->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = new OutboxRelayTestIntegrationEvent(Carbon::now());

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event));

        $deliveries = DB::table('outbox_deliveries')
            ->orderBy('channel')
            ->get();

        self::assertCount(2, $deliveries);
        self::assertSame(['suppressed', 'suppressed'], $deliveries->pluck('status')->all());
        self::assertSame('suppressed', DB::table('outbox_messages')->value('status'));
        self::assertSame(0, (int) DB::table('outbox_messages')->value('attempts'));
    }

    public function test_immediate_relay_outage_does_not_unwind_committed_domain_transaction(): void
    {
        $connection = DB::connection();
        $connection->rollBack();
        $failRelay = true;

        DB::listen(static function (QueryExecuted $query) use (&$failRelay): void {
            $sql = strtolower(ltrim($query->sql));
            if ($failRelay && str_starts_with($sql, 'select') && str_contains($sql, 'outbox_deliveries')) {
                $failRelay = false;
                throw new \RuntimeException('Temporary outbox database outage.');
            }
        });

        try {
            DB::transaction(fn () => app(OutboxMessageWriter::class)->record(new OutboxRelayTestMandatoryIntegrationEvent(Carbon::now())));

            self::assertDatabaseCount('outbox_messages', 1);
            self::assertSame(
                ['pending', 'pending'],
                DB::table('outbox_deliveries')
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

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'event_type' => '*',
                'mode' => ProcessingMode::NEVER->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $event = new OutboxRelayTestMandatoryIntegrationEvent(Carbon::now());

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event));

        $deliveries = DB::table('outbox_deliveries')
            ->orderBy('channel')
            ->get();

        self::assertCount(2, $deliveries);
        self::assertSame(['pending', 'pending'], $deliveries->pluck('status')->all());
        self::assertTrue($deliveries->every(fn ($delivery): bool => $delivery->published_at === null));

        self::assertSame(2, app(OutboxRelay::class)->relay());
        $published = DB::table('outbox_deliveries')->orderBy('channel')->get();
        self::assertSame(['published', 'published'], $published->pluck('status')->all());
        self::assertTrue($published->every(fn ($delivery): bool => $delivery->published_at !== null));
    }

    private function throwSimulatedDomainFailure(): void
    {
        throw new \RuntimeException('Simulated domain write failure.');
    }

    private function createDelivery(string $channel, string $status): string
    {
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'id' => $messageId,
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
            'channel' => $channel,
            'available_at' => now()->subSecond(),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $deliveryId;
    }

    private function createDueDelivery(?string $correlationId = null, ?string $causationId = null): string
    {
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'id' => $messageId,
            'event_type' => 'order.confirmed',
            'schema_version' => 1,
            'payload' => json_encode(['order_id' => 'order-2'], JSON_THROW_ON_ERROR),
            'correlation_id' => $correlationId,
            'causation_id' => $causationId,
            'occurred_at' => now()->subMinute(),
            'available_at' => now()->subMinute(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('outbox_deliveries')->insert([
            'id' => $deliveryId,
            'outbox_message_id' => $messageId,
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
