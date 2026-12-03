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
}
