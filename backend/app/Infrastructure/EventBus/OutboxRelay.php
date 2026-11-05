<?php

declare(strict_types=1);

namespace App\Infrastructure\EventBus;

use Illuminate\Contracts\Events\Dispatcher;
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
        $deliveries = $this->claim(max(1, min($limit, 1000)));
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
                        'status' => $failed ? 'failed' : 'pending',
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
    private function claim(int $limit): array
    {
        return DB::transaction(function () use ($limit): array {
            $staleBefore = now()->subMinutes(self::STALE_AFTER_MINUTES);

            $deliveries = DB::table('outbox_deliveries as delivery')
                ->join('outbox_messages as message', 'message.id', '=', 'delivery.outbox_message_id')
                ->where(function ($query) use ($staleBefore): void {
                    $query->where(function ($pending): void {
                        $pending->where('delivery.status', 'pending')
                            ->where('delivery.available_at', '<=', now());
                    })->orWhere(function ($stale) use ($staleBefore): void {
                        $stale->where('delivery.status', 'processing')
                            ->where('delivery.updated_at', '<=', $staleBefore);
                    });
                })
                ->orderBy('delivery.available_at')
                ->orderBy('message.occurred_at')
                ->limit($limit)
                ->lockForUpdate()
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
                        'attempts' => DB::raw('attempts + 1'),
                        'updated_at' => now(),
                    ]);
                $delivery->attempts = (int) $delivery->attempts + 1;
            }

            return $deliveries->all();
        });
    }
}
