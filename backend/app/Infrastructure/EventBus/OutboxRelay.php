<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

final class OutboxRelay
{
    private const MAX_ATTEMPTS = 8;

    private const STALE_AFTER_MINUTES = 5;

    public function __construct(
        private readonly Dispatcher $events,
    ) {}

    public function relay(int $limit = 100): int
    {
        return $this->dispatchClaimed(
            $this->claimAutomatic(max(1, min($limit, 1000))),
            'pending',
        );
    }

    /**
     * Explicitly process only the authenticated account's manually queued replication deliveries.
     * Notification deliveries and other accounts are never selected by this operation.
     */
    public function relayManualForTenant(string $tenantId, int $limit = 100): int
    {
        return $this->dispatchClaimed(
            $this->claimManualReplication($tenantId, max(1, min($limit, 1000))),
            'manual',
        );
    }

    /**
     * @param array<int, object> $deliveries
     */
    private function dispatchClaimed(array $deliveries, string $failureStatus): int
    {
        $published = 0;

        foreach ($deliveries as $delivery) {
            try {
                $payload = json_decode(
                    (string) $delivery->payload,
                    true,
                    512,
                    JSON_THROW_ON_ERROR,
                );

                if (! is_array($payload)) {
                    throw new JsonException('Outbox payload must decode to an object or array.');
                }

                $this->events->dispatch(new IntegrationEventPublished(
                    deliveryId: (string) $delivery->delivery_id,
                    messageId: (string) $delivery->message_id,
                    tenantId: (string) $delivery->tenant_id,
                    channel: (string) $delivery->channel,
                    eventType: (string) $delivery->event_type,
                    schemaVersion: (int) $delivery->schema_version,
                    payload: $payload,
                ));

                DB::table('outbox_deliveries')
                    ->where('id', $delivery->delivery_id)
                    ->where('status', 'processing')
                    ->update([
                        'status' => 'published',
                        'published_at' => now(),
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);

                $published++;
            } catch (Throwable $exception) {
                $attempts = (int) $delivery->attempts;
                $failed = $attempts >= self::MAX_ATTEMPTS;
                $backoffSeconds = min(3600, 15 * (2 ** min($attempts, 8)));

                DB::table('outbox_deliveries')
                    ->where('id', $delivery->delivery_id)
                    ->where('status', 'processing')
                    ->update([
                        'status' => $failed ? 'failed' : $failureStatus,
                        'available_at' => now()->addSeconds($backoffSeconds),
                        'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                        'updated_at' => now(),
                    ]);
            }
        }

        return $published;
    }

    /**
     * @return array<int, object>
     */
    private function claimAutomatic(int $limit): array
    {
        return $this->claim($limit, function ($query): void {
            $staleBefore = now()->subMinutes(self::STALE_AFTER_MINUTES);

            $query->where(function ($eligible) use ($staleBefore): void {
                $eligible->where(function ($pending): void {
                    $pending->where('delivery.status', 'pending')
                        ->where('delivery.available_at', '<=', now());
                })->orWhere(function ($stale) use ($staleBefore): void {
                    $stale->where('delivery.status', 'processing')
                        ->where('delivery.trigger_source', 'automatic')
                        ->where('delivery.updated_at', '<=', $staleBefore);
                });
            });
        }, 'automatic');
    }

    /**
     * @return array<int, object>
     */
    private function claimManualReplication(string $tenantId, int $limit): array
    {
        return $this->claim($limit, function ($query) use ($tenantId): void {
            $staleBefore = now()->subMinutes(self::STALE_AFTER_MINUTES);

            $query->where('delivery.tenant_id', $tenantId)
                ->where('delivery.channel', 'replication')
                ->where(function ($eligible) use ($staleBefore): void {
                    $eligible->where(function ($manual): void {
                        $manual->where('delivery.status', 'manual')
                            ->where('delivery.available_at', '<=', now());
                    })->orWhere(function ($stale) use ($staleBefore): void {
                        $stale->where('delivery.status', 'processing')
                            ->where('delivery.trigger_source', 'manual')
                            ->where('delivery.updated_at', '<=', $staleBefore);
                    });
                });
        }, 'manual');
    }

    /**
     * @param callable(Builder): void $eligibility
     * @return array<int, object>
     */
    private function claim(int $limit, callable $eligibility, string $triggerSource): array
    {
        return DB::transaction(function () use ($limit, $eligibility, $triggerSource): array {
            $query = DB::table('outbox_deliveries as delivery')
                ->join('outbox_messages as message', 'message.id', '=', 'delivery.outbox_message_id');

            $eligibility($query);

            $deliveries = $query
                ->orderBy('message.occurred_at')
                ->orderBy('delivery.available_at')
                ->orderBy('delivery.id')
                ->limit($limit)
                ->lockForUpdate()
                ->skipLocked()
                ->select([
                    'delivery.id as delivery_id',
                    'delivery.tenant_id',
                    'delivery.channel',
                    'delivery.attempts',
                    'message.id as message_id',
                    'message.event_type',
                    'message.schema_version',
                    'message.payload',
                ])
                ->get();

            foreach ($deliveries as $delivery) {
                DB::table('outbox_deliveries')
                    ->where('id', $delivery->delivery_id)
                    ->update([
                        'status' => 'processing',
                        'trigger_source' => $triggerSource,
                        'attempts' => DB::raw('attempts + 1'),
                        'updated_at' => now(),
                    ]);
                $delivery->attempts = (int) $delivery->attempts + 1;
            }

            return $deliveries->all();
        });
    }
}
