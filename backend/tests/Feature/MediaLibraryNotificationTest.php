<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Asset\Infrastructure\Consumers\NotifyUserMediaAssetTransferredToSite;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class MediaLibraryNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_media_transfer_notification_is_persisted_idempotently_for_original_owner(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Media Owner',
            'media-transfer-notification@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        $ownerId = (int) $owner->id;
        $messageId = (string) Str::uuid();

        $event = new IntegrationEventPublished(
            deliveryId: (string) Str::uuid(),
            messageId: $messageId,
            tenantId: $tenantId,
            channel: 'notification',
            eventType: 'user_media.asset.transferred_to_site',
            schemaVersion: 1,
            payload: [
                'source_asset_id' => 101,
                'destination_asset_id' => 202,
                'original_owner_user_id' => $ownerId,
                'operation_actor_user_id' => $ownerId,
                'operation' => 'copy',
                'request_id' => 'media-notification-test',
            ],
        );

        $consumer = app(NotifyUserMediaAssetTransferredToSite::class);
        $consumer->handle($event);
        $consumer->handle($event);

        $notification = DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $ownerId)
            ->where('type', 'user_media.asset.transferred_to_site')
            ->first();

        self::assertNotNull($notification);
        self::assertSame(1, DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $ownerId)
            ->where('type', 'user_media.asset.transferred_to_site')
            ->count());

        $payload = json_decode((string) $notification->data, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($tenantId, $payload['tenant_id']);
        self::assertSame('copy', $payload['operation']);
        self::assertSame(101, $payload['source_asset_id']);
        self::assertSame(202, $payload['destination_asset_id']);
    }

    public function test_bulk_operation_notification_contains_batch_actor_timestamp_and_per_file_results(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Media Bulk Owner',
            'media-bulk-notification@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        $ownerId = (int) $owner->id;
        $messageId = (string) Str::uuid();
        $occurredAt = '2026-12-03T19:30:00+00:00';

        $event = new IntegrationEventPublished(
            deliveryId: (string) Str::uuid(),
            messageId: $messageId,
            tenantId: $tenantId,
            channel: 'notification',
            eventType: 'user_media.bulk_operation.completed',
            schemaVersion: 1,
            payload: [
                'original_owner_user_id' => $ownerId,
                'operation_actor_user_id' => $ownerId,
                'operation' => 'hard_delete',
                'summary' => ['requested' => 2, 'queued' => 1, 'failed' => 1],
                'results' => [
                    ['asset_id' => 31, 'status' => 'queued', 'code' => null],
                    ['asset_id' => 32, 'status' => 'failed', 'code' => 'ASSET_PURGE_BLOCKED'],
                ],
                'request_id' => 'media-bulk-notification-test',
                'occurred_at' => $occurredAt,
            ],
        );

        $consumer = app(NotifyUserMediaAssetTransferredToSite::class);
        $consumer->handle($event);
        $consumer->handle($event);

        $notification = DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $ownerId)
            ->where('type', 'user_media.bulk_operation.completed')
            ->first();

        self::assertNotNull($notification);
        self::assertSame(1, DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $ownerId)
            ->where('type', 'user_media.bulk_operation.completed')
            ->count());

        $payload = json_decode((string) $notification->data, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($messageId, $payload['batch_id']);
        self::assertSame($occurredAt, $payload['occurred_at']);
        self::assertSame('Media Bulk Owner', $payload['operation_actor_name']);
        self::assertSame('hard_delete', $payload['operation']);
        self::assertSame(2, $payload['summary']['requested']);
        self::assertCount(2, $payload['results']);
    }
}

