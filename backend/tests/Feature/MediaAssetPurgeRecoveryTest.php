<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CleanupMediaTransferSnapshot;
use App\Jobs\PurgeMediaAsset;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Modules\Asset\Application\Services\MediaTransferArtifactManifest;
use Modules\Asset\Application\Services\TransferUserMediaAssetToSite;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use RuntimeException;
use Tests\TestCase;

final class MediaAssetPurgeRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_reconciliation_preserves_an_active_transfer_lease(): void
    {
        [, $tenantId] = $this->owner('media-transfer-active-lease@example.com');
        $operationKey = (string) Str::uuid();
        $path = 'site-media/active-transfer-object.txt';
        $manifest = app(MediaTransferArtifactManifest::class);
        $manifest->begin($operationKey, [
            'source_library' => 'user',
            'source_asset_id' => 900099,
            'destination_library' => 'site',
            'operation' => 'copy',
        ]);
        $manifest->recordPath($operationKey, 'media_private', $path);
        Storage::disk('media_private')->put($path, 'active object');

        self::assertSame(0, $manifest->reconcileStale(0));
        Storage::disk('media_private')->assertExists($path);
        Storage::disk('media_private')->assertExists('media-transfer-manifests/'.$operationKey.'.json');
    }

    public function test_crash_left_transfer_artifacts_are_cleaned_from_the_durable_storage_journal(): void
    {
        [, $tenantId] = $this->owner('media-transfer-crash-journal@example.com');
        $operationKey = (string) Str::uuid();
        $path = 'site-media/crash-leftover-object.txt';
        $manifest = app(MediaTransferArtifactManifest::class);

        $manifest->begin($operationKey, [
            'source_library' => 'user',
            'source_asset_id' => 900001,
            'destination_library' => 'site',
            'operation' => 'copy',
        ]);
        $manifest->recordPath($operationKey, 'media_private', $path);
        Storage::disk('media_private')->put($path, 'object left by a crashed request');

        DB::table('media_asset_transfer_operation_leases')->where('operation_key', $operationKey)->update(['lease_expires_at' => now()->subSecond()]);
        self::assertSame(1, $manifest->reconcileStale(0));
        Storage::disk('media_private')->assertMissing($path);
        Storage::disk('media_private')->assertMissing('media-transfer-manifests/'.$operationKey.'.json');
    }

    public function test_crash_reconciliation_preserves_artifacts_for_a_committed_transfer_lineage(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-committed-journal@example.com');
        $operationKey = (string) Str::uuid();
        $sourceAssetId = 900002;
        $path = 'site-media/committed-transfer-object.txt';
        $manifest = app(MediaTransferArtifactManifest::class);

        $manifest->begin($operationKey, [
            'source_library' => 'user',
            'source_asset_id' => $sourceAssetId,
            'destination_library' => 'site',
            'operation' => 'copy',
        ]);
        $manifest->recordPath($operationKey, 'media_private', $path);
        Storage::disk('media_private')->put($path, 'object owned by committed destination');

        DB::table('media_asset_transfer_lineages')->insert([
            'lineage_id' => hash('sha256', $tenantId.'|user|'.$sourceAssetId),
            'source_library' => 'user',
            'source_asset_id' => $sourceAssetId,
            'source_owner_user_id' => (int) $owner->id,
            'destination_library' => 'site',
            'destination_asset_id' => 900003,
            'destination_owner_user_id' => null,
            'original_owner_user_id' => (int) $owner->id,
            'operation_actor_user_id' => (int) $owner->id,
            'operation' => 'copy',
            'transfer_operation_key' => $operationKey,
            'request_id' => 'committed-journal-test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('media_asset_transfer_operation_leases')->where('operation_key', $operationKey)->update(['lease_expires_at' => now()->subSecond()]);
        self::assertSame(1, $manifest->reconcileStale(0));
        Storage::disk('media_private')->assertExists($path);
        Storage::disk('media_private')->assertMissing('media-transfer-manifests/'.$operationKey.'.json');
    }

    public function test_partial_storage_failure_is_retried_from_the_durable_manifest(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-recovery@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('recoverable.txt', 'canonical media bytes'),
        ])->assertCreated();

        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);

        $versionPath = 'site-media/versions/recovery-version.txt';
        Storage::disk('media_private')->put($versionPath, 'version bytes');
        DB::table('site_media_asset_versions')->insert([
            'asset_id' => $assetId,
            'version_number' => 2,
            'storage_disk' => 'media_private',
            'original_path' => $versionPath,
            'checksum_sha256' => hash('sha256', 'version bytes'),
            'byte_size' => strlen('version bytes'),
            'created_by_user_id' => (int) $owner->id,
            'created_at' => now(),
        ]);

        DB::table('site_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        $realDisk = Storage::disk('media_private');
        $failingDisk = Mockery::mock($realDisk)->makePartial();
        $deleteCalls = 0;
        $failingDisk->shouldReceive('delete')->andReturnUsing(
            static function (mixed $path) use ($realDisk, &$deleteCalls): bool {
                $deleteCalls++;
                if ($deleteCalls === 2) {
                    return false;
                }

                return $realDisk->delete($path);
            },
        );
        Storage::getFacadeRoot()->set('media_private', $failingDisk);

        $job = new PurgeMediaAsset('site', (int) $owner->id, $assetId, 'purge-recovery-request');
        try {
            $job->handle();
            self::fail('The simulated second storage deletion must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Physical media deletion failed.', $exception->getMessage());
        }

        self::assertDatabaseHas('site_media_assets', ['id' => $assetId]);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $job->operationKey,
            'status' => 'retryable',
        ]);
        Storage::disk('media_private')->assertMissing((string) $asset->original_path);
        $realDisk->assertExists($versionPath);

        Storage::getFacadeRoot()->set('media_private', $realDisk);
        $job->handle();

        self::assertDatabaseMissing('site_media_assets', ['id' => $assetId]);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $job->operationKey,
            'status' => 'completed',
        ]);
        $realDisk->assertMissing((string) $asset->original_path);
        $realDisk->assertMissing($versionPath);
    }

    public function test_failed_move_restores_the_original_and_cancels_the_transfer_generation(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-rollback@example.com');
        $sourceUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('rollback-source.txt', 'rollback canonical bytes'),
        ])->assertCreated();
        $sourceAssetId = (int) $sourceUpload->json('asset.id');
        $sourcePath = (string) DB::table('user_media_assets')->where('id', $sourceAssetId)->value('original_path');
        $sourceVersionPath = 'user-media/'.$owner->id.'/versions/rollback-version.txt';
        Storage::disk('media_private')->put($sourceVersionPath, 'rollback version bytes');
        DB::table('user_media_asset_versions')->insert([
            'owner_user_id' => (int) $owner->id,
            'asset_id' => $sourceAssetId,
            'version_number' => 2,
            'storage_disk' => 'media_private',
            'original_path' => $sourceVersionPath,
            'checksum_sha256' => hash('sha256', 'rollback version bytes'),
            'byte_size' => strlen('rollback version bytes'),
            'created_at' => now(),
        ]);

        $realDisk = Storage::disk('media_private');
        $failingDisk = Mockery::mock($realDisk)->makePartial();
        $deleteCalls = 0;
        $failingDisk->shouldReceive('delete')->andReturnUsing(
            static function (mixed $path) use ($realDisk, &$deleteCalls): bool {
                $deleteCalls++;
                if ($deleteCalls === 2) {
                    return false;
                }

                return $realDisk->delete($path);
            },
        );
        Storage::getFacadeRoot()->set('media_private', $failingDisk);

        try {
            app(TransferUserMediaAssetToSite::class)->execute(
                actorId: (int) $owner->id,
                sourceOwnerId: (int) $owner->id,
                assetId: $sourceAssetId,
                destinationFolderId: null,
                requestedOperation: 'move',
                requestId: 'failed-move-rollback',
                publishOwnerNotification: false,
            );
            self::fail('A failed source hard delete must abort the transfer.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('rolled back to the original User Gallery', $exception->getMessage());
        }

        Storage::getFacadeRoot()->set('media_private', $realDisk);

        self::assertDatabaseHas('user_media_assets', [
            'id' => $sourceAssetId,
            'deleted_at' => null,
        ]);
        $realDisk->assertExists($sourcePath);
        self::assertSame('rollback canonical bytes', $realDisk->get($sourcePath));
        $realDisk->assertExists($sourceVersionPath);
        self::assertSame('rollback version bytes', $realDisk->get($sourceVersionPath));
        self::assertDatabaseCount('site_media_assets', 0);
        self::assertDatabaseCount('media_asset_transfer_lineages', 1);
        self::assertDatabaseHas('media_asset_transfer_lineages', [
            'source_asset_id' => $sourceAssetId,
            'operation' => 'rolled_back',
        ]);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'library' => 'user',
            'asset_id' => $sourceAssetId,
            'status' => 'cancelled',
        ]);
        $purgeOperation = DB::table('media_asset_purge_operations')
            ->where('library', 'user')
            ->where('asset_id', $sourceAssetId)
            ->first();
        $lineageOperationKey = DB::table('media_asset_transfer_lineages')
            ->where('source_library', 'user')
            ->where('source_asset_id', $sourceAssetId)
            ->value('transfer_operation_key');
        self::assertNotNull($purgeOperation);
        self::assertNotSame($purgeOperation->operation_key, $lineageOperationKey);
        self::assertSame($lineageOperationKey, $purgeOperation->transfer_operation_key);
        self::assertSame([], $realDisk->allFiles('site-media'));
    }

    public function test_all_known_live_reference_types_block_purge_until_the_reference_is_removed(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-references@example.com');
        $ownerId = (int) $owner->id;

        $siteUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site-reference.txt', 'site bytes'),
        ])->assertCreated();
        $siteAssetId = (int) $siteUpload->json('asset.id');
        $siteAsset = DB::table('site_media_assets')->where('id', $siteAssetId)->first();
        self::assertNotNull($siteAsset);
        DB::table('site_media_assets')->where('id', $siteAssetId)->update(['deleted_at' => now()->subDays(31)]);

        DB::table('site_media_usages')->insert([
            'asset_id' => $siteAssetId,
            'content_type' => 'content_page',
            'content_id' => '1',
            'usage_key' => 'body',
            'alt_override_set' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $siteJob = new PurgeMediaAsset('site', $ownerId, $siteAssetId, 'site-reference-test');
        $siteJob->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $siteJob->operationKey,
            'status' => 'blocked',
        ]);
        Storage::disk('media_private')->assertExists((string) $siteAsset->original_path);
        DB::table('site_media_usages')->where('asset_id', $siteAssetId)->delete();

        DB::table('site_media_watermark_presets')->insert([
            'name' => 'Protected site logo',
            'kind' => 'logo',
            'level' => 'site',
            'logo_asset_id' => $siteAssetId,
            'config' => json_encode([], JSON_THROW_ON_ERROR),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $siteJob->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $siteJob->operationKey,
            'status' => 'blocked',
        ]);
        DB::table('site_media_watermark_presets')->where('logo_asset_id', $siteAssetId)->delete();
        $siteJob->handle();
        self::assertDatabaseMissing('site_media_assets', ['id' => $siteAssetId]);

        $userUpload = $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('user-reference.txt', 'user bytes'),
        ])->assertCreated();
        $userAssetId = (int) $userUpload->json('asset.id');
        $userAsset = DB::table('user_media_assets')->where('id', $userAssetId)->first();
        self::assertNotNull($userAsset);
        DB::table('user_media_assets')->where('id', $userAssetId)->update(['deleted_at' => now()->subDays(31)]);
        DB::table('users')->where('id', $ownerId)->update(['avatar_asset_id' => $userAssetId]);

        $userJob = new PurgeMediaAsset('user', $ownerId, $userAssetId, 'user-reference-test');
        $userJob->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $userJob->operationKey,
            'status' => 'blocked',
        ]);
        Storage::disk('media_private')->assertExists((string) $userAsset->original_path);
        DB::table('users')->where('id', $ownerId)->update(['avatar_asset_id' => null]);

        $otherAvatarOwner = User::factory()->create(['avatar_asset_id' => $userAssetId]);
        $userJob->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $userJob->operationKey,
            'status' => 'blocked',
        ]);
        DB::table('users')->where('id', $otherAvatarOwner->id)->update(['avatar_asset_id' => null]);

        DB::table('user_media_watermark_presets')->insert([
            'owner_user_id' => $ownerId,
            'name' => 'Protected user logo',
            'kind' => 'logo',
            'level' => 'user',
            'logo_asset_id' => $userAssetId,
            'config' => json_encode([], JSON_THROW_ON_ERROR),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userJob->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $userJob->operationKey,
            'status' => 'blocked',
        ]);
        DB::table('user_media_watermark_presets')->where('logo_asset_id', $userAssetId)->delete();
        $userJob->handle();
        self::assertDatabaseMissing('user_media_assets', ['id' => $userAssetId]);
    }

    public function test_database_failure_after_storage_removal_is_recovered_on_retry(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-database-failure@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('database-failure.txt', 'database failure bytes'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        DB::table('site_media_assets')->where('id', $assetId)->update(['deleted_at' => now()->subDays(31)]);

        $failDeleteOnce = true;
        DB::listen(static function (QueryExecuted $query) use (&$failDeleteOnce, $assetId): void {
            $sql = strtolower(ltrim($query->sql));
            if (! $failDeleteOnce
                || ! str_starts_with($sql, 'delete from')
                || ! str_contains($sql, 'site_media_assets')
                || ! in_array($assetId, $query->bindings, true)) {
                return;
            }

            $failDeleteOnce = false;
            throw new RuntimeException('Simulated database delete failure.');
        });

        $job = new PurgeMediaAsset('site', (int) $owner->id, $assetId, 'purge-database-failure');
        try {
            $job->handle();
            self::fail('The simulated database delete failure must be raised.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated database delete failure.', $exception->getMessage());
        }

        self::assertDatabaseHas('site_media_assets', ['id' => $assetId]);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $job->operationKey,
            'status' => 'retryable',
        ]);
        Storage::disk('media_private')->assertMissing((string) $asset->original_path);

        $job->handle();

        self::assertDatabaseMissing('site_media_assets', ['id' => $assetId]);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $job->operationKey,
            'status' => 'completed',
        ]);
    }

    public function test_unclassified_foreign_key_references_are_discovered_and_block_purge(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-foreign-key@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('foreign-key-reference.txt', 'referenced bytes'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        DB::table('site_media_assets')->where('id', $assetId)->update(['deleted_at' => now()->subDays(31)]);

        Schema::create('media_asset_external_references', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asset_id')->constrained('site_media_assets')->restrictOnDelete();
        });
        DB::table('media_asset_external_references')->insert([
            'asset_id' => $assetId,
        ]);

        $job = new PurgeMediaAsset('site', (int) $owner->id, $assetId, 'foreign-key-reference-test');
        $job->handle();

        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $job->operationKey,
            'status' => 'blocked',
        ]);
        Storage::disk('media_private')->assertExists((string) $asset->original_path);

        $userUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('user-foreign-key-reference.txt', 'user referenced bytes'),
        ])->assertCreated();
        $userAssetId = (int) $userUpload->json('asset.id');
        $userAsset = DB::table('user_media_assets')->where('id', $userAssetId)->first();
        self::assertNotNull($userAsset);
        DB::table('user_media_assets')->where('id', $userAssetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        Schema::create('media_user_external_references', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asset_id')->constrained('user_media_assets')->restrictOnDelete();
        });
        DB::table('media_user_external_references')->insert([
            'asset_id' => $userAssetId,
        ]);

        $userJob = new PurgeMediaAsset('user', (int) $owner->id, $userAssetId, 'user-foreign-key-reference-test');
        $userJob->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $userJob->operationKey,
            'status' => 'blocked',
        ]);
        Storage::disk('media_private')->assertExists((string) $userAsset->original_path);
    }

    public function test_transfer_cleanup_removes_a_partially_written_destination_object(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-partial-write@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('transfer-source.txt', 'transfer source bytes'),
        ])->assertCreated();
        $sourceAssetId = (int) $upload->json('asset.id');

        $realDisk = Storage::disk('media_private');
        $before = $realDisk->allFiles('site-media');
        $failingDisk = Mockery::mock($realDisk)->makePartial();
        $failingDisk->shouldReceive('put')->andReturnUsing(
            static function (string $path, mixed $contents) use ($realDisk): bool {
                if (str_starts_with($path, 'site-media/')) {
                    // Simulate a destination write that leaves a partial object.
                    $realDisk->put($path, $contents);

                    return false;
                }

                // The durable transfer journal must remain writable.
                return $realDisk->put($path, $contents);
            },
        );
        Storage::getFacadeRoot()->set('media_private', $failingDisk);

        try {
            app(TransferUserMediaAssetToSite::class)->execute(
                actorId: (int) $owner->id,
                sourceOwnerId: (int) $owner->id,
                assetId: $sourceAssetId,
                destinationFolderId: null,
                requestedOperation: 'copy',
                requestId: 'partial-transfer-write',
                publishOwnerNotification: false,
            );
            self::fail('The simulated partial destination write must fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('Transferred media could not be stored.', $exception->getMessage());
        }

        Storage::getFacadeRoot()->set('media_private', $realDisk);
        self::assertSame($before, $realDisk->allFiles('site-media'));
        self::assertDatabaseHas('user_media_assets', ['id' => $sourceAssetId]);
        self::assertDatabaseMissing('site_media_assets', ['original_name' => 'transfer-source.txt']);
    }

    public function test_failed_transfer_snapshot_cleanup_can_be_retried(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-cleanup-retry@example.com');
        $operationKey = (string) Str::uuid();
        $path = 'site-media/rollback-snapshot-retry.txt';
        Storage::disk('media_private')->put($path, 'snapshot bytes');

        DB::table('media_asset_purge_operations')->insert([
            'id' => (string) Str::uuid(),
            'operation_key' => $operationKey,
            'library' => 'site',
            'owner_user_id' => null,
            'asset_id' => 999,
            'request_id' => null,
            'actor_user_id' => (int) $owner->id,
            'bypass_retention' => true,
            'status' => 'rollback_cleanup_failed',
            'path_manifest' => json_encode([['disk' => 'media_private', 'path' => $path]], JSON_THROW_ON_ERROR),
            'deleted_paths' => json_encode([], JSON_THROW_ON_ERROR),
            'attempts' => 1,
            'available_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new CleanupMediaTransferSnapshot($operationKey))->handle();

        Storage::disk('media_private')->assertMissing($path);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $operationKey,
            'status' => 'cancelled',
        ]);
        $manifest = DB::table('media_asset_purge_operations')
            ->where('operation_key', $operationKey)
            ->value('path_manifest');
        self::assertSame([], json_decode((string) $manifest, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_a_cancelled_purge_generation_does_not_block_a_later_delete_cycle(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-generation@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('purge-generation.txt', 'generation bytes'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        DB::table('site_media_assets')->where('id', $assetId)->update(['deleted_at' => now()->subDays(31)]);
        DB::table('site_media_assets')->where('id', $assetId)->update(['deleted_at' => null]);

        $firstJob = new PurgeMediaAsset(
            'site', (int) $owner->id, $assetId, 'purge-generation-one',
        );

        // The worker receives the job after the asset has already been restored.
        $firstJob->handle();

        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $firstJob->operationKey,
            'status' => 'cancelled',
        ]);
        self::assertDatabaseHas('site_media_assets', ['id' => $assetId]);

        // A later delete is a new lifecycle and must not inherit the cancelled ledger row.
        DB::table('site_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);
        $secondJob = new PurgeMediaAsset(
            'site', (int) $owner->id, $assetId, 'purge-generation-two',
        );
        $secondJob->handle();

        self::assertNotSame($firstJob->operationKey, $secondJob->operationKey);
        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $secondJob->operationKey,
            'status' => 'completed',
        ]);
        self::assertDatabaseMissing('site_media_assets', ['id' => $assetId]);
    }

    public function test_missing_asset_with_empty_manifest_is_blocked_not_marked_completed(): void
    {
        [$owner] = $this->owner('media-purge-empty-manifest@example.com');
        $operationKey = (string) Str::uuid();
        $assetId = 987654322;

        DB::table('media_asset_purge_operations')->insert([
            'id' => (string) Str::uuid(),
            'operation_key' => $operationKey,
            'library' => 'site',
            'owner_user_id' => null,
            'asset_id' => $assetId,
            'request_id' => 'empty-manifest-test',
            'actor_user_id' => (int) $owner->id,
            'bypass_retention' => true,
            'status' => 'retryable',
            'path_manifest' => json_encode([], JSON_THROW_ON_ERROR),
            'deleted_paths' => json_encode([], JSON_THROW_ON_ERROR),
            'attempts' => 1,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new PurgeMediaAsset(
            'site',
            (int) $owner->id,
            $assetId,
            'empty-manifest-test',
            operationKey: $operationKey,
        ))->handle();

        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $operationKey,
            'status' => 'blocked',
            'last_error' => 'The asset is missing and its purge manifest is empty; physical deletion cannot be verified.',
        ]);
        self::assertDatabaseMissing('media_asset_purge_operations', [
            'operation_key' => $operationKey,
            'status' => 'completed',
        ]);
    }

    public function test_malformed_manifest_does_not_mark_missing_asset_purge_as_completed(): void
    {
        [$owner] = $this->owner('media-purge-malformed-manifest@example.com');
        $assetId = 987654321;
        $operationKey = (string) Str::uuid();

        DB::table('media_asset_purge_operations')->insert([
            'id' => (string) Str::uuid(),
            'operation_key' => $operationKey,
            'library' => 'site',
            'owner_user_id' => null,
            'asset_id' => $assetId,
            'request_id' => 'malformed-manifest-test',
            'actor_user_id' => (int) $owner->id,
            'bypass_retention' => true,
            'status' => 'retryable',
            'path_manifest' => json_encode([['disk' => 'media_private']], JSON_THROW_ON_ERROR),
            'deleted_paths' => json_encode([], JSON_THROW_ON_ERROR),
            'attempts' => 1,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $job = new PurgeMediaAsset(
            'site',
            (int) $owner->id,
            $assetId,
            'malformed-manifest-test',
            operationKey: $operationKey,
        );

        try {
            $job->handle();
            self::fail('A malformed durable manifest must block purge completion.');
        } catch (RuntimeException $exception) {
            self::assertSame('The media purge path manifest contains an invalid entry.', $exception->getMessage());
        }

        self::assertDatabaseHas('media_asset_purge_operations', [
            'operation_key' => $operationKey,
            'status' => 'retryable',
        ]);
        self::assertDatabaseMissing('media_asset_purge_operations', [
            'operation_key' => $operationKey,
            'status' => 'completed',
        ]);
    }

    /** @return array{User, string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Media Purge Owner',
            $email,
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
