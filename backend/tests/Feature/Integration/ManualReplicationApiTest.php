<?php

declare(strict_types=1);

namespace Tests\Feature\Integration;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class ManualReplicationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_read_account_scoped_manual_replication_status(): void
    {
        [$owner, $tenantId] = $this->owner('manual-status-owner@example.test');
        $otherTenantId = $this->owner('manual-status-other@example.test')[1];

        $this->createDelivery($tenantId, 'replication', 'manual');
        $this->createDelivery($tenantId, 'replication', 'failed');
        $this->createDelivery($tenantId, 'notification', 'manual');
        $this->createDelivery($otherTenantId, 'replication', 'manual');

        $this->actingAs($owner)->getJson('/api/v1/integrations/replication/status')
            ->assertOk()
            ->assertJsonPath('data.pending', 1)
            ->assertJsonPath('data.processing', 0)
            ->assertJsonPath('data.failed', 1)
            ->assertJsonPath('data.last_synced_at', null);
    }

    public function test_sync_now_processes_only_current_account_manual_replication_and_audits_result(): void
    {
        Event::fake([IntegrationEventPublished::class]);

        [$owner, $tenantId] = $this->owner('manual-sync-owner@example.test');
        $otherTenantId = $this->owner('manual-sync-other@example.test')[1];

        $replicationId = $this->createDelivery($tenantId, 'replication', 'manual');
        $notificationId = $this->createDelivery($tenantId, 'notification', 'manual');
        $otherTenantDeliveryId = $this->createDelivery($otherTenantId, 'replication', 'manual');

        $this->actingAs($owner)->postJson('/api/v1/integrations/replication/sync-now', ['limit' => 10])
            ->assertOk()
            ->assertJsonPath('data.published', 1)
            ->assertJsonPath('data.pending', 0);

        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $replicationId)->value('status'));
        self::assertSame('manual', DB::table('outbox_deliveries')->where('id', $notificationId)->value('status'));
        self::assertSame('manual', DB::table('outbox_deliveries')->where('id', $otherTenantDeliveryId)->value('status'));

        Event::assertDispatchedTimes(IntegrationEventPublished::class, 1);
        self::assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => (int) $owner->getAuthIdentifier(),
            'event_key' => 'integrations.replication.manual_sync',
        ]);
    }

    public function test_owner_can_retry_only_a_failed_replication_delivery_and_audits_it(): void
    {
        Event::fake([IntegrationEventPublished::class]);

        [$owner, $tenantId] = $this->owner('manual-retry-owner@example.test');
        $deliveryId = $this->createDelivery($tenantId, 'replication', 'failed');
        DB::table('outbox_deliveries')->where('id', $deliveryId)->update([
            'attempts' => 8,
            'last_error' => 'Adapter unavailable.',
        ]);

        $this->actingAs($owner)
            ->postJson("/api/v1/integrations/replication/failed/{$deliveryId}/retry")
            ->assertOk()
            ->assertJsonPath('data.delivery_id', $deliveryId)
            ->assertJsonPath('data.previous_attempts', 8)
            ->assertJsonPath('data.published', 1)
            ->assertJsonPath('data.failed', 0);

        self::assertSame('published', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('status'));
        self::assertSame(1, (int) DB::table('outbox_deliveries')->where('id', $deliveryId)->value('attempts'));
        self::assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => (int) $owner->getAuthIdentifier(),
            'event_key' => 'integrations.replication.retry_failed',
        ]);
        Event::assertDispatchedTimes(IntegrationEventPublished::class, 1);
    }

    public function test_failed_retry_cannot_target_notification_or_another_account(): void
    {
        [$owner, $tenantId] = $this->owner('manual-retry-scope-owner@example.test');
        $otherTenantId = $this->owner('manual-retry-scope-other@example.test')[1];
        $notificationId = $this->createDelivery($tenantId, 'notification', 'failed');
        $otherTenantDeliveryId = $this->createDelivery($otherTenantId, 'replication', 'failed');

        $this->actingAs($owner)
            ->postJson("/api/v1/integrations/replication/failed/{$notificationId}/retry")
            ->assertNotFound();
        $this->postJson("/api/v1/integrations/replication/failed/{$otherTenantDeliveryId}/retry")
            ->assertNotFound();

        self::assertSame('failed', DB::table('outbox_deliveries')->where('id', $notificationId)->value('status'));
        self::assertSame('failed', DB::table('outbox_deliveries')->where('id', $otherTenantDeliveryId)->value('status'));
    }

    public function test_member_without_manual_sync_permission_is_denied(): void
    {
        [$owner, $tenantId] = $this->owner('manual-sync-permission-owner@example.test');
        $member = User::factory()->create();
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => (int) $member->getAuthIdentifier(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $deliveryId = $this->createDelivery($tenantId, 'replication', 'manual');

        $this->actingAs($member)->postJson('/api/v1/integrations/replication/sync-now')->assertForbidden();

        self::assertSame('manual', DB::table('outbox_deliveries')->where('id', $deliveryId)->value('status'));
        self::assertDatabaseMissing('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => (int) $member->getAuthIdentifier(),
            'event_key' => 'integrations.replication.manual_sync',
        ]);
    }

    public function test_sync_now_rejects_invalid_batch_limits(): void
    {
        [$owner] = $this->owner('manual-sync-validation-owner@example.test');

        $this->actingAs($owner)->postJson('/api/v1/integrations/replication/sync-now', ['limit' => 1001])
            ->assertUnprocessable();
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Manual Replication Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }

    private function createDelivery(string $tenantId, string $channel, string $status): string
    {
        $messageId = (string) Str::uuid();
        $deliveryId = (string) Str::uuid();

        DB::table('outbox_messages')->insert([
            'id' => $messageId,
            'tenant_id' => $tenantId,
            'event_type' => 'order.confirmed',
            'schema_version' => 1,
            'payload' => json_encode(['order_id' => 'manual-api-order'], JSON_THROW_ON_ERROR),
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
            'channel' => $channel,
            'available_at' => now()->subSecond(),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $deliveryId;
    }
}
