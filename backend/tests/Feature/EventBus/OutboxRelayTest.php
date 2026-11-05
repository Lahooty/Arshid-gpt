<?php

declare(strict_types=1);

namespace Tests\Feature\EventBus;

use App\Infrastructure\EventBus\IntegrationEvent;
use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Infrastructure\EventBus\OutboxMessageWriter;
use App\Infrastructure\EventBus\OutboxRelay;
use App\Infrastructure\EventBus\ProcessingMode;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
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

        $event = new class($occurredAt) implements IntegrationEvent {
            public function __construct(private readonly Carbon $time)
            {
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

            public function deduplicationKey(): ?string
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
        };

        DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event, $tenantId));

        $deliveries = DB::table('outbox_deliveries')->orderBy('channel')->get()->keyBy('channel');

        self::assertSame('manual', $deliveries['replication']->status);
        self::assertSame('pending', $deliveries['notification']->status);
        self::assertSame(
            $occurredAt->copy()->addSeconds(10)->timestamp,
            Carbon::parse($deliveries['notification']->available_at)->timestamp,
        );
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
