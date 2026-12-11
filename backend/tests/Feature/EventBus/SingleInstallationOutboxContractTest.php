<?php

declare(strict_types=1);

namespace Tests\Feature\EventBus;

use App\Infrastructure\EventBus\IntegrationEvent;
use App\Infrastructure\EventBus\OutboxMessageWriter;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SingleInstallationOutboxContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_bus_storage_has_no_tenant_partition_columns(): void
    {
        foreach ([
            'outbox_messages',
            'outbox_deliveries',
            'replication_policies',
            'notification_delivery_policies',
            'integration_consumer_receipts',
            'integration_aggregate_sequences',
            'integration_consumer_aggregate_offsets',
        ] as $table) {
            self::assertFalse(
                Schema::hasColumn($table, 'tenant_id'),
                "{$table} must be installation-local and must not contain tenant_id.",
            );
        }
    }

    public function test_writer_persists_event_and_delivery_records_without_tenant_context(): void
    {
        $event = new SingleInstallationOutboxTestEvent(new DateTimeImmutable('now'));
        $messageId = DB::transaction(
            fn (): string => app(OutboxMessageWriter::class)->record($event),
        );

        self::assertDatabaseHas('outbox_messages', [
            'id' => $messageId,
            'event_type' => 'tests.installation.outbox',
        ]);
        self::assertSame(
            2,
            DB::table('outbox_deliveries')->where('outbox_message_id', $messageId)->count(),
        );
    }
}

final readonly class SingleInstallationOutboxTestEvent implements IntegrationEvent
{
    public function __construct(private DateTimeImmutable $time) {}

    public function eventType(): string
    {
        return 'tests.installation.outbox';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function payload(): array
    {
        return ['test' => true];
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->time;
    }

    public function deduplicationKey(): ?string
    {
        return 'tests.installation.outbox.single';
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
