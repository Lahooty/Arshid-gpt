<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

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
        $occurredAt = $event->occurredAt();

        $deduplicationKey = $event->deduplicationKey();
        $payload = $event->payload();

        if ($event instanceof AggregateIntegrationEvent) {
            $aggregateType = $event->aggregateType();
            $aggregateId = $event->aggregateId();

            DB::table('integration_aggregate_sequences')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'aggregate_type' => $aggregateType,
                'aggregate_id' => $aggregateId,
                'last_version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sequence = DB::table('integration_aggregate_sequences')
                ->where('tenant_id', $tenantId)
                ->where('aggregate_type', $aggregateType)
                ->where('aggregate_id', $aggregateId)
                ->lockForUpdate()
                ->first();

            if ($sequence === null) {
                throw new LogicException('Aggregate event sequence could not be allocated.');
            }

            $aggregateVersion = (int) $sequence->last_version + 1;
            DB::table('integration_aggregate_sequences')
                ->where('id', $sequence->id)
                ->update(['last_version' => $aggregateVersion, 'updated_at' => now()]);

            $payload['_aggregate'] = [
                'type' => $aggregateType,
                'id' => $aggregateId,
                'version' => $aggregateVersion,
            ];
        }

        $message = [
            'id' => $id,
            'tenant_id' => $tenantId,
            'event_type' => $event->eventType(),
            'schema_version' => $event->schemaVersion(),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'deduplication_key' => $deduplicationKey,
            'correlation_id' => $event->correlationId(),
            'causation_id' => $event->causationId(),
            'occurred_at' => $occurredAt,
            'available_at' => $occurredAt,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($deduplicationKey === null) {
            DB::table('outbox_messages')->insert($message);
        } else {
            $inserted = DB::table('outbox_messages')->insertOrIgnore($message);

            if ($inserted === 0) {
                $existingId = DB::table('outbox_messages')
                    ->where('tenant_id', $tenantId)
                    ->where('deduplication_key', $deduplicationKey)
                    ->value('id');

                if ($existingId === null) {
                    throw new LogicException('Outbox message could not be persisted.');
                }

                return (string) $existingId;
            }
        }

        $policies = app(ProcessingPolicyResolver::class);
        $mandatory = $event instanceof MandatoryIntegrationEvent;
        $mandatoryReplication = $event instanceof MandatoryReplicationIntegrationEvent;
        $requiresImmediateRelay = $mandatory;

        foreach ([
            'replication' => $policies->replicationMode($tenantId, $event->eventType()),
            'notification' => $policies->notificationMode($tenantId, $event->eventType()),
        ] as $channel => $mode) {
            $channelMandatory = $mandatory || ($mandatoryReplication && $channel === 'replication');
            $status = match (true) {
                $channelMandatory => 'pending',
                $mode === ProcessingMode::MANUAL => 'manual',
                $mode === ProcessingMode::NEVER => 'suppressed',
                default => 'pending',
            };

            $interval = $channelMandatory ? 0 : $mode->intervalInSeconds();
            $availableAt = $interval === null || $interval === 0
                ? $occurredAt
                : $occurredAt->modify("+{$interval} seconds");

            if ($channelMandatory || ($status === 'pending' && $mode === ProcessingMode::REALTIME)) {
                $requiresImmediateRelay = true;
            }

            DB::table('outbox_deliveries')->insert([
                'id' => (string) Str::uuid(),
                'outbox_message_id' => $id,
                'tenant_id' => $tenantId,
                'channel' => $channel,
                'available_at' => $availableAt,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($requiresImmediateRelay) {
            DB::afterCommit(static function (): void {
                try {
                    app(OutboxRelay::class)->relay();
                } catch (Throwable $exception) {
                    // The outbox row is already committed. Never let a relay outage
                    // unwind the caller and trigger cleanup of committed domain data.
                    report($exception);
                }
            });
        }

        return $id;
    }
}
