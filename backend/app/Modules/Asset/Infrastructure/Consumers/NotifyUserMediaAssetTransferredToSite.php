<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Consumers;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class NotifyUserMediaAssetTransferredToSite
{
    private const CONSUMER = 'asset.notify-user-media-transfer.v1';

    public function handle(IntegrationEventPublished $event): void
    {
        if ($event->channel !== 'notification') {
            return;
        }

        if ($event->eventType === 'user_media.bulk_operation.completed') {
            $this->notifyBulkOperation($event);

            return;
        }

        if ($event->eventType === 'user_media.asset.returned_to_original_owner') {
            $this->notifyReturnedAsset($event);

            return;
        }

        if ($event->eventType !== 'user_media.asset.transferred_to_site') {
            return;
        }

        if ($event->schemaVersion !== 1) {
            throw new RuntimeException('Unsupported user media transfer notification schema version.');
        }

        $ownerId = $this->positiveInteger($event->payload['original_owner_user_id'] ?? null, 'original_owner_user_id');
        $actorId = $this->positiveInteger($event->payload['operation_actor_user_id'] ?? null, 'operation_actor_user_id');
        $sourceAssetId = $this->positiveInteger($event->payload['source_asset_id'] ?? null, 'source_asset_id');
        $destinationAssetId = $this->positiveInteger($event->payload['destination_asset_id'] ?? null, 'destination_asset_id');
        $operation = $event->payload['operation'] ?? null;

        if (! in_array($operation, ['copy', 'move'], true)) {
            throw new InvalidArgumentException('User media transfer notification operation is invalid.');
        }

        DB::transaction(function () use ($event, $ownerId, $actorId, $sourceAssetId, $destinationAssetId, $operation): void {
            $inserted = DB::table('integration_consumer_receipts')->insertOrIgnore([
                'consumer' => self::CONSUMER,
                'message_id' => $event->messageId,
                'tenant_id' => $event->tenantId,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return;
            }

            $ownerExists = DB::table('identity_memberships')
                ->where('tenant_id', $event->tenantId)
                ->where('user_id', $ownerId)
                ->where('status', 'active')
                ->exists();

            if (! $ownerExists) {
                return;
            }

            $message = $operation === 'move'
                ? 'فایل شخصی شما به کتابخانه رسانه سایت منتقل شد.'
                : 'یک نسخه از فایل شخصی شما در کتابخانه رسانه سایت ایجاد شد.';

            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'user_media.asset.transferred_to_site',
                'notifiable_type' => User::class,
                'notifiable_id' => $ownerId,
                'data' => json_encode([
                    'tenant_id' => $event->tenantId,
                    'event_type' => $event->eventType,
                    'message' => $message,
                    'operation' => $operation,
                    'source_asset_id' => $sourceAssetId,
                    'destination_asset_id' => $destinationAssetId,
                    'original_owner_user_id' => $ownerId,
                    'operation_actor_user_id' => $actorId,
                    'request_id' => $event->payload['request_id'] ?? null,
                    'batch_id' => $event->messageId,
                    'occurred_at' => $event->payload['occurred_at'] ?? null,
                    'operation_actor_name' => DB::table('users')->where('id', $actorId)->value('name'),
                ], JSON_THROW_ON_ERROR),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function notifyReturnedAsset(IntegrationEventPublished $event): void
    {
        if ($event->schemaVersion !== 1) {
            throw new RuntimeException('Unsupported original-owner return notification schema version.');
        }

        $ownerId = $this->positiveInteger($event->payload['original_owner_user_id'] ?? null, 'original_owner_user_id');
        $actorId = $this->positiveInteger($event->payload['operation_actor_user_id'] ?? null, 'operation_actor_user_id');
        $sourceAssetId = $this->positiveInteger($event->payload['source_asset_id'] ?? null, 'source_asset_id');
        $destinationAssetId = $this->positiveInteger($event->payload['destination_asset_id'] ?? null, 'destination_asset_id');

        DB::transaction(function () use ($event, $ownerId, $actorId, $sourceAssetId, $destinationAssetId): void {
            $inserted = DB::table('integration_consumer_receipts')->insertOrIgnore([
                'consumer' => self::CONSUMER,
                'message_id' => $event->messageId,
                'tenant_id' => $event->tenantId,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return;
            }

            if (! DB::table('identity_memberships')
                ->where('tenant_id', $event->tenantId)
                ->where('user_id', $ownerId)
                ->where('status', 'active')
                ->exists()) {
                return;
            }

            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'user_media.asset.returned_to_original_owner',
                'notifiable_type' => User::class,
                'notifiable_id' => $ownerId,
                'data' => json_encode([
                    'tenant_id' => $event->tenantId,
                    'event_type' => $event->eventType,
                    'message' => 'فایل شما از کتابخانه رسانه سایت به گالری شخصی‌تان بازگردانده شد.',
                    'operation' => 'move',
                    'source_asset_id' => $sourceAssetId,
                    'destination_asset_id' => $destinationAssetId,
                    'original_owner_user_id' => $ownerId,
                    'operation_actor_user_id' => $actorId,
                    'request_id' => $event->payload['request_id'] ?? null,
                    'batch_id' => $event->messageId,
                    'occurred_at' => $event->payload['occurred_at'] ?? null,
                    'operation_actor_name' => DB::table('users')->where('id', $actorId)->value('name'),
                ], JSON_THROW_ON_ERROR),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function notifyBulkOperation(IntegrationEventPublished $event): void
    {
        if ($event->schemaVersion !== 1) {
            throw new RuntimeException('Unsupported user media bulk notification schema version.');
        }

        $ownerId = $this->positiveInteger($event->payload['original_owner_user_id'] ?? null, 'original_owner_user_id');
        $actorId = $this->positiveInteger($event->payload['operation_actor_user_id'] ?? null, 'operation_actor_user_id');
        $operation = $event->payload['operation'] ?? null;
        $summary = $event->payload['summary'] ?? null;
        $results = $event->payload['results'] ?? null;
        if (! is_string($operation) || ! is_array($summary) || ! is_array($results)) {
            throw new InvalidArgumentException('User media bulk notification payload is invalid.');
        }

        DB::transaction(function () use ($event, $ownerId, $actorId, $operation, $summary, $results): void {
            $inserted = DB::table('integration_consumer_receipts')->insertOrIgnore([
                'consumer' => self::CONSUMER,
                'message_id' => $event->messageId,
                'tenant_id' => $event->tenantId,
                'processed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return;
            }

            if (! DB::table('identity_memberships')->where('tenant_id', $event->tenantId)->where('user_id', $ownerId)->where('status', 'active')->exists()) {
                return;
            }

            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'user_media.bulk_operation.completed',
                'notifiable_type' => User::class,
                'notifiable_id' => $ownerId,
                'data' => json_encode([
                    'tenant_id' => $event->tenantId,
                    'event_type' => $event->eventType,
                    'message' => 'گزارش عملیات گروهی روی فایل‌های شخصی شما آماده است.',
                    'operation' => $operation,
                    'summary' => $summary,
                    'results' => $results,
                    'original_owner_user_id' => $ownerId,
                    'operation_actor_user_id' => $actorId,
                    'request_id' => $event->payload['request_id'] ?? null,
                    'batch_id' => $event->messageId,
                    'occurred_at' => $event->payload['occurred_at'] ?? null,
                    'operation_actor_name' => DB::table('users')->where('id', $actorId)->value('name'),
                ], JSON_THROW_ON_ERROR),
                'read_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function positiveInteger(mixed $value, string $field): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < 1) {
            throw new InvalidArgumentException('User media transfer notification requires a valid '.$field.'.');
        }

        return $value;
    }
}
