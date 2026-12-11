<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\OutboxRelay;
use App\Jobs\PurgeMediaAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use ReflectionMethod;
use Tests\TestCase;

final class MediaLibraryTransferSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_bulk_transfer_uses_each_assets_real_owner_and_is_idempotent_by_lineage(): void
    {
        [$owner, $tenantId] = $this->owner('media-lineage-owner@example.com');
        $secondOwner = $this->member($tenantId, 'Second Media Owner');
        $actor = $this->member($tenantId, 'Media Admin');
        $this->grant($tenantId, (int) $actor->id, [
            'user_media.assets.manage',
            'user_media.assets.view_all',
            'site_media.assets.manage',
        ]);

        $firstAssetId = $this->uploadUserAsset($owner, 'first-owner.txt', 'first owner bytes');
        $secondAssetId = $this->uploadUserAsset($secondOwner, 'second-owner.txt', 'second owner bytes');

        $response = $this->actingAs($actor)->postJson('/api/v1/media/user/assets/bulk-transfer-to-site', [
            'asset_ids' => [$firstAssetId, $secondAssetId],
            'source_owner_user_id' => (int) $actor->id,
            'operation' => 'copy',
            'folder_id' => null,
        ])->assertOk()
            ->assertJsonPath('summary.succeeded', 2)
            ->assertJsonPath('results.0.source_owner_user_id', (int) $owner->id)
            ->assertJsonPath('results.1.source_owner_user_id', (int) $secondOwner->id);

        self::assertDatabaseHas('user_media_assets', ['id' => $firstAssetId, 'owner_user_id' => (int) $owner->id]);
        self::assertDatabaseHas('user_media_assets', ['id' => $secondAssetId, 'owner_user_id' => (int) $secondOwner->id]);
        self::assertDatabaseCount('media_asset_transfer_lineages', 2);

        $firstDestinationId = (int) $response->json('results.0.destination_asset_id');
        $this->actingAs($actor)->postJson('/api/v1/media/user/assets/bulk-transfer-to-site', [
            'asset_ids' => [$firstAssetId],
            'operation' => 'copy',
            'folder_id' => null,
        ])->assertOk()->assertJsonPath('results.0.destination_asset_id', $firstDestinationId);

        self::assertDatabaseCount('site_media_assets', 2);
        $metadata = json_decode(
            (string) DB::table('site_media_assets')->where('id', $firstDestinationId)->value('metadata'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame((int) $owner->id, $metadata['transferred_from']['original_owner_user_id'] ?? null);
        self::assertSame((int) $actor->id, $metadata['transferred_from']['operation_actor_user_id'] ?? null);
    }

    public function test_site_to_user_transfer_cannot_return_another_users_asset_to_the_actor(): void
    {

        [$owner, $tenantId] = $this->owner('media-reverse-owner@example.com');
        $actor = $this->member($tenantId, 'Media Admin');
        $this->grant($tenantId, (int) $actor->id, [
            'user_media.assets.manage',
            'user_media.assets.view_all',
            'user_media.assets.restore_original_owner',
            'site_media.assets.manage',
        ]);

        $sourceAssetId = $this->uploadUserAsset($owner, 'original-owner.txt', 'original owner bytes');
        $sourceUserPath = (string) DB::table('user_media_assets')->where('id', $sourceAssetId)->value('original_path');
        $transfer = $this->actingAs($actor)->postJson('/api/v1/media/user/assets/'.$sourceAssetId.'/transfer-to-site', [
            'operation' => 'move',
            'folder_id' => null,
        ])->assertOk();

        self::assertDatabaseMissing('user_media_assets', ['id' => $sourceAssetId]);
        Storage::disk('media_private')->assertMissing($sourceUserPath);
        $siteAssetId = (int) $transfer->json('asset.id');
        $sourceSitePath = (string) DB::table('site_media_assets')->where('id', $siteAssetId)->value('original_path');

        // Deliberately corrupt descriptive metadata. The lineage record must remain authoritative.
        $siteMetadata = json_decode(
            (string) DB::table('site_media_assets')->where('id', $siteAssetId)->value('metadata'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $siteMetadata['transferred_from']['original_owner_user_id'] = (int) $actor->id;
        $siteMetadata['transferred_from']['owner_user_id'] = (int) $actor->id;
        DB::table('site_media_assets')->where('id', $siteAssetId)->update([
            'metadata' => json_encode($siteMetadata, JSON_THROW_ON_ERROR),
        ]);

        $restored = $this->actingAs($actor)->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'move',
            // A forged destination must be ignored; the persisted original owner is authoritative.
            'destination_owner_user_id' => (int) $actor->id,
        ])->assertOk()->assertJsonPath('destination_owner_user_id', (int) $owner->id);

        $restoredAssetId = (int) $restored->json('asset.id');
        self::assertDatabaseHas('user_media_assets', [
            'id' => $restoredAssetId,
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $owner->id,
        ]);
        self::assertDatabaseMissing('site_media_assets', ['id' => $siteAssetId]);
        Storage::disk('media_private')->assertMissing($sourceSitePath);
        self::assertDatabaseCount('media_asset_transfer_lineages', 2);
        app(OutboxRelay::class)->relay();
        self::assertDatabaseHas('notifications', [
            'type' => 'user_media.asset.returned_to_original_owner',
            'notifiable_id' => (int) $owner->id,
        ]);
        $notification = DB::table('notifications')
            ->where('type', 'user_media.asset.returned_to_original_owner')
            ->where('notifiable_id', (int) $owner->id)
            ->first();
        self::assertNotNull($notification);
        $notificationData = json_decode((string) $notification->data, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame((int) $actor->id, $notificationData['operation_actor_user_id']);
        self::assertSame((int) $owner->id, $notificationData['original_owner_user_id']);
    }

    public function test_bulk_site_to_user_transfer_returns_each_asset_to_its_persisted_original_owner(): void
    {
        [$owner, $tenantId] = $this->owner('bulk-return-original-owner@example.com');
        $actor = $this->member($tenantId, 'Bulk Return Admin');
        $this->grant($tenantId, (int) $actor->id, [
            'site_media.assets.manage',
            'user_media.assets.manage',
            'user_media.assets.view_all',
            'user_media.assets.restore_original_owner',
        ]);

        $userAssetId = $this->uploadUserAsset($owner, 'bulk-return.txt', 'bulk return bytes');
        $toSite = $this->actingAs($actor)->postJson('/api/v1/media/user/assets/'.$userAssetId.'/transfer-to-site', [
            'operation' => 'move',
            'folder_id' => null,
        ])->assertOk();
        $siteAssetId = (int) $toSite->json('asset.id');

        $response = $this->actingAs($actor)->postJson('/api/v1/media/site/assets/bulk-transfer-to-user', [
            'asset_ids' => [$siteAssetId],
            'operation' => 'move',
        ])->assertOk()
            ->assertJsonPath('summary.succeeded', 1)
            ->assertJsonPath('results.0.status', 'success')
            ->assertJsonPath('results.0.destination_owner_user_id', (int) $owner->id);

        $destinationId = (int) $response->json('results.0.destination_asset_id');
        self::assertDatabaseHas('user_media_assets', [
            'id' => $destinationId,
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $owner->id,
        ]);
        self::assertDatabaseMissing('site_media_assets', ['id' => $siteAssetId]);
    }

    public function test_move_lineage_supports_repeated_user_site_user_cycles(): void
    {
        [$owner, $tenantId] = $this->owner('media-repeated-lineage@example.com');
        $userAssetOne = $this->uploadUserAsset($owner, 'cycle-one.txt', 'cycle bytes');

        $userPathOne = (string) DB::table('user_media_assets')->where('id', $userAssetOne)->value('original_path');
        $toSiteOne = $this->actingAs($owner)->postJson('/api/v1/media/user/assets/'.$userAssetOne.'/transfer-to-site', [
            'operation' => 'move',
            'folder_id' => null,
        ])->assertOk();
        $siteAssetOne = (int) $toSiteOne->json('asset.id');
        self::assertDatabaseMissing('user_media_assets', ['id' => $userAssetOne]);
        Storage::disk('media_private')->assertMissing($userPathOne);

        $sitePathOne = (string) DB::table('site_media_assets')->where('id', $siteAssetOne)->value('original_path');
        $toUserOne = $this->actingAs($owner)->postJson('/api/v1/media/site/assets/'.$siteAssetOne.'/transfer-to-user', [
            'operation' => 'move',
        ])->assertOk();
        $userAssetTwo = (int) $toUserOne->json('asset.id');
        self::assertDatabaseMissing('site_media_assets', ['id' => $siteAssetOne]);
        Storage::disk('media_private')->assertMissing($sitePathOne);

        $userPathTwo = (string) DB::table('user_media_assets')->where('id', $userAssetTwo)->value('original_path');
        $toSiteTwo = $this->actingAs($owner)->postJson('/api/v1/media/user/assets/'.$userAssetTwo.'/transfer-to-site', [
            'operation' => 'move',
            'folder_id' => null,
        ])->assertOk();
        $siteAssetTwo = (int) $toSiteTwo->json('asset.id');
        self::assertDatabaseMissing('user_media_assets', ['id' => $userAssetTwo]);
        Storage::disk('media_private')->assertMissing($userPathTwo);

        $sitePathTwo = (string) DB::table('site_media_assets')->where('id', $siteAssetTwo)->value('original_path');
        $toUserTwo = $this->actingAs($owner)->postJson('/api/v1/media/site/assets/'.$siteAssetTwo.'/transfer-to-user', [
            'operation' => 'move',
        ])->assertOk();
        $userAssetThree = (int) $toUserTwo->json('asset.id');
        self::assertDatabaseMissing('site_media_assets', ['id' => $siteAssetTwo]);
        Storage::disk('media_private')->assertMissing($sitePathTwo);

        self::assertDatabaseHas('user_media_assets', [
            'id' => $userAssetThree,
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $owner->id,
        ]);
        self::assertDatabaseCount('site_media_assets', 0);
        self::assertDatabaseCount('user_media_assets', 1);
        self::assertDatabaseCount('media_asset_transfer_lineages', 4);
        self::assertSame(
            1,
            DB::table('media_asset_transfer_lineages')
                ->where('tenant_id', $tenantId)
                ->distinct()
                ->count('lineage_id'),
        );
    }

    public function test_lineage_reconciliation_uses_transfer_audit_when_original_user_asset_was_purged(): void
    {
        [$owner, $tenantId] = $this->owner('media-lineage-reconcile-owner@example.com');
        $ownerId = (int) $owner->id;

        $sourceUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('lineage-original.txt', 'original bytes'),
        ])->assertCreated();
        $sourceUserAssetId = (int) $sourceUpload->json('asset.id');

        $siteUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('lineage-site.txt', 'site bytes'),
        ])->assertCreated();
        $siteAssetId = (int) $siteUpload->json('asset.id');

        $destinationUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('lineage-returned.txt', 'returned bytes'),
        ])->assertCreated();
        $destinationUserAssetId = (int) $destinationUpload->json('asset.id');

        DB::table('user_media_audit_events')->insert([
            'tenant_id' => $tenantId,
            'actor_user_id' => $ownerId,
            'owner_user_id' => $ownerId,
            'asset_id' => $sourceUserAssetId,
            'action' => 'asset.transferred_to_site_media',
            'request_id' => 'lineage-reconcile-test',
            'metadata' => json_encode([
                'operation' => 'move',
                'source_asset_id' => $sourceUserAssetId,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        DB::table('user_media_assets')->where('id', $sourceUserAssetId)->delete();

        $lineageId = hash('sha256', $tenantId.'|user|'.$sourceUserAssetId);
        DB::table('media_asset_transfer_lineages')->insert([
            [
                'tenant_id' => $tenantId,
                'lineage_id' => $lineageId,
                'source_library' => 'user',
                'source_asset_id' => $sourceUserAssetId,
                'source_owner_user_id' => $ownerId + 100000,
                'destination_library' => 'site',
                'destination_asset_id' => $siteAssetId,
                'destination_owner_user_id' => null,
                'original_owner_user_id' => $ownerId + 100000,
                'operation_actor_user_id' => $ownerId,
                'operation' => 'move',
                'request_id' => 'lineage-reconcile-test',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'tenant_id' => $tenantId,
                'lineage_id' => $lineageId,
                'source_library' => 'site',
                'source_asset_id' => $siteAssetId,
                'source_owner_user_id' => $ownerId + 100000,
                'destination_library' => 'user',
                'destination_asset_id' => $destinationUserAssetId,
                'destination_owner_user_id' => $ownerId,
                'original_owner_user_id' => $ownerId + 100000,
                'operation_actor_user_id' => $ownerId,
                'operation' => 'move',
                'request_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $migration = require database_path('migrations/2026_12_04_000001_reconcile_media_asset_transfer_lineage_owners.php');
        if (! is_object($migration)) {
            self::fail('The lineage reconciliation migration did not return an object.');
        }

        (new ReflectionMethod($migration, 'up'))->invoke($migration);

        $siteLineage = DB::table('media_asset_transfer_lineages')
            ->where('tenant_id', $tenantId)
            ->where('destination_library', 'site')
            ->where('destination_asset_id', $siteAssetId)
            ->first();
        $userLineage = DB::table('media_asset_transfer_lineages')
            ->where('tenant_id', $tenantId)
            ->where('destination_library', 'user')
            ->where('destination_asset_id', $destinationUserAssetId)
            ->first();

        self::assertNotNull($siteLineage);
        self::assertNotNull($userLineage);
        self::assertSame($ownerId, (int) $siteLineage->original_owner_user_id);
        self::assertSame($ownerId, (int) $siteLineage->source_owner_user_id);
        self::assertSame($ownerId, (int) $userLineage->original_owner_user_id);
        self::assertSame($ownerId, (int) $userLineage->source_owner_user_id);
        self::assertSame($ownerId, (int) $userLineage->destination_owner_user_id);
    }

    public function test_native_site_asset_import_requires_an_independent_permission_and_original_uploader(): void
    {
        [$owner, $tenantId] = $this->owner('native-site-media-owner@example.com');
        $actor = $this->member($tenantId, 'Native Site Uploader');
        $otherActor = $this->member($tenantId, 'Other Media Admin');
        $this->grant($tenantId, (int) $actor->id, [
            'site_media.assets.create',
            'site_media.assets.manage',
            'user_media.assets.manage',
        ]);
        $this->grant($tenantId, (int) $otherActor->id, [
            'site_media.assets.manage',
            'user_media.assets.manage',
            'user_media.assets.import_site_asset',
        ]);

        $upload = $this->actingAs($actor)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('native-site.txt', 'native site bytes'),
        ])->assertCreated();

        $siteAssetId = (int) $upload->json('asset.id');

        $this->actingAs($actor)->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'copy',
        ])->assertStatus(403)
            ->assertJsonPath('error.code', 'MEDIA_PERMISSION_DENIED');

        $this->grant($tenantId, (int) $actor->id, ['user_media.assets.import_site_asset']);

        $this->actingAs($otherActor)->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'copy',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'MEDIA_ORIGINAL_OWNER_UNKNOWN');

        $this->actingAs($actor)->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'copy',
        ])->assertOk()
            ->assertJsonPath('operation', 'copy')
            ->assertJsonPath('destination_owner_user_id', (int) $actor->id);

        self::assertDatabaseHas('site_media_assets', [
            'id' => $siteAssetId,
            'tenant_id' => $tenantId,
            'deleted_at' => null,
        ]);
        self::assertDatabaseHas('user_media_assets', [
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $actor->id,
            'original_name' => 'native-site.txt',
        ]);
    }

    public function test_bulk_hard_delete_uses_each_assets_owner_and_records_separate_owner_reports(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-owner-one@example.com');
        $secondOwner = $this->member($tenantId, 'Second Purge Owner');
        $actor = $this->member($tenantId, 'Purge Admin');
        $this->grant($tenantId, (int) $actor->id, [
            'user_media.assets.purge',
            'user_media.assets.view_all',
        ]);

        $firstAssetId = $this->uploadUserAsset($owner, 'purge-one.txt', 'purge one');
        $secondAssetId = $this->uploadUserAsset($secondOwner, 'purge-two.txt', 'purge two');
        DB::table('user_media_assets')->whereIn('id', [$firstAssetId, $secondAssetId])->update(['deleted_at' => now()]);

        $this->actingAs($actor)->postJson('/api/v1/media/user/assets/bulk-purge', [
            'asset_ids' => [$firstAssetId, $secondAssetId],
        ])->assertAccepted()
            ->assertJsonPath('summary.queued', 2)
            ->assertJsonPath('results.0.source_owner_user_id', (int) $owner->id)
            ->assertJsonPath('results.1.source_owner_user_id', (int) $secondOwner->id);

        self::assertDatabaseHas('user_media_audit_events', [
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $owner->id,
            'action' => 'asset.bulk_operation_completed',
        ]);
        self::assertDatabaseHas('user_media_audit_events', [
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $secondOwner->id,
            'action' => 'asset.bulk_operation_completed',
        ]);
    }

    public function test_user_media_gallery_rejects_folder_filters_and_keeps_search_and_sort_filters_available(): void
    {
        [$owner] = $this->owner('media-gallery-filters@example.com');
        $this->uploadUserAsset($owner, 'zeta-document.txt', 'zeta document');
        $this->uploadUserAsset($owner, 'alpha-document.txt', 'alpha document');

        $this->actingAs($owner)->getJson('/api/v1/media/user/assets?folder_id=1')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'USER_MEDIA_FOLDERS_DISABLED');

        $this->actingAs($owner)->getJson('/api/v1/media/user/assets?q=document&type=document&sort=name&direction=asc')
            ->assertOk()
            ->assertJsonPath('assets.total', 2)
            ->assertJsonPath('assets.data.0.name', 'alpha-document.txt')
            ->assertJsonPath('assets.data.1.name', 'zeta-document.txt');

        $this->actingAs($owner)->getJson('/api/v1/media/user/folders')->assertNotFound();
    }

    public function test_transfer_pending_assets_are_not_exposed_in_gallery_listing(): void
    {
        [$owner] = $this->owner('media-transfer-pending-hidden@example.com');
        $assetId = $this->uploadUserAsset($owner, 'pending-transfer.txt', 'pending bytes');

        DB::table('user_media_assets')->where('id', $assetId)->update([
            'processing_status' => 'transfer_pending',
        ]);

        $response = $this->actingAs($owner)->getJson('/api/v1/media/user/assets')
            ->assertOk()
            ->assertJsonPath('assets.total', 0);

        self::assertSame([], $response->json('assets.data'));
        self::assertDatabaseHas('user_media_assets', [
            'id' => $assetId,
            'processing_status' => 'transfer_pending',
        ]);
    }

    public function test_transfer_pending_user_asset_is_hidden_from_admin_detail_and_download(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-pending-admin@example.com');
        $actor = $this->member($tenantId, 'Pending Asset Admin');
        $this->grant($tenantId, (int) $actor->id, ['user_media.assets.view_all']);
        $assetId = $this->uploadUserAsset($owner, 'pending-admin.txt', 'pending admin bytes');

        DB::table('user_media_assets')->where('id', $assetId)->update([
            'processing_status' => 'transfer_pending',
        ]);

        $this->actingAs($actor)->getJson('/api/v1/media/user/admin/assets/'.$assetId)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'ASSET_NOT_FOUND');

        $this->actingAs($actor)->getJson('/api/v1/media/user/admin/assets')
            ->assertOk()
            ->assertJsonPath('assets.total', 0);

        $this->actingAs($owner)->getJson('/api/v1/media/user/assets/'.$assetId.'/download')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'ASSET_NOT_FOUND');
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }

    private function member(string $tenantId, string $name): User
    {
        $member = User::factory()->create(['name' => $name]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $member;
    }

    /** @param list<string> $keys */
    private function grant(string $tenantId, int $userId, array $keys): void
    {
        foreach ($keys as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            self::assertNotNull($permissionId, 'Missing permission '.$key);
            DB::table('identity_user_permission_overrides')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'permission_id' => $permissionId,
                'effect' => 'allow',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function uploadUserAsset(User $owner, string $name, string $contents): int
    {
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);

        if ((int) $account->owner_user_id !== (int) $owner->id) {
            $this->grant((string) $account->tenant_id, (int) $owner->id, ['user_media.assets.create']);
        }

        $response = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent($name, $contents),
        ])->assertCreated();

        return (int) $response->json('asset.id');
    }

    public function test_admin_bulk_delete_and_restore_process_each_original_owner_and_schedule_retention(): void
    {
        Queue::fake([PurgeMediaAsset::class]);

        [$owner, $tenantId] = $this->owner('media-bulk-delete-owner@example.com');
        $secondOwner = $this->member($tenantId, 'Second Delete Owner');
        $actor = $this->member($tenantId, 'Delete Admin');
        $this->grant($tenantId, (int) $actor->id, [
            'user_media.assets.delete',
            'user_media.assets.restore',
            'user_media.assets.view_all',
        ]);

        $firstAssetId = $this->uploadUserAsset($owner, 'delete-one.txt', 'delete one');
        $secondAssetId = $this->uploadUserAsset($secondOwner, 'delete-two.txt', 'delete two');

        $this->actingAs($actor)->postJson('/api/v1/media/user/assets/bulk-delete', [
            'asset_ids' => [$firstAssetId, $secondAssetId],
        ])->assertOk()
            ->assertJsonPath('summary.succeeded', 2)
            ->assertJsonPath('results.0.source_owner_user_id', (int) $owner->id)
            ->assertJsonPath('results.1.source_owner_user_id', (int) $secondOwner->id);

        self::assertNotNull(DB::table('user_media_assets')->where('id', $firstAssetId)->value('deleted_at'));
        self::assertNotNull(DB::table('user_media_assets')->where('id', $secondAssetId)->value('deleted_at'));
        self::assertDatabaseHas('user_media_audit_events', [
            'owner_user_id' => (int) $owner->id,
            'action' => 'asset.bulk_operation_completed',
        ]);
        self::assertDatabaseHas('user_media_audit_events', [
            'owner_user_id' => (int) $secondOwner->id,
            'action' => 'asset.bulk_operation_completed',
        ]);

        $this->actingAs($actor)->postJson('/api/v1/media/user/assets/bulk-restore', [
            'asset_ids' => [$firstAssetId, $secondAssetId],
        ])->assertOk()->assertJsonPath('summary.succeeded', 2);

        self::assertNull(DB::table('user_media_assets')->where('id', $firstAssetId)->value('deleted_at'));
        self::assertNull(DB::table('user_media_assets')->where('id', $secondAssetId)->value('deleted_at'));
    }

    public function test_user_media_restore_is_rejected_after_the_configured_retention_window(): void
    {
        [$owner] = $this->owner('media-retention-expired@example.com');
        $assetId = $this->uploadUserAsset($owner, 'expired-trash.txt', 'expired trash');
        DB::table('user_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        $this->actingAs($owner)->postJson('/api/v1/media/user/assets/'.$assetId.'/restore')
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'ASSET_RETENTION_EXPIRED');
    }
}
