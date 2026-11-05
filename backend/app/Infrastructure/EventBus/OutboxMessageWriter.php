<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class OutboxMessageWriter
{
    /**
     * Must be called inside the same database transaction as the domain change.
     */
    public function record(IntegrationEvent $event, string $tenantId): string
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Outbox messages must be recorded inside the domain transaction.');
        }

        $id = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'event_type' => $event->eventType(),
            'schema_version' => $event->schemaVersion(),
            'payload' => json_encode($event->payload(), JSON_THROW_ON_ERROR),
            'deduplication_key' => $event->deduplicationKey(),
            'correlation_id' => $event->correlationId(),
            'causation_id' => $event->causationId(),
            'occurred_at' => $event->occurredAt(),
            'available_at' => $event->occurredAt(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
