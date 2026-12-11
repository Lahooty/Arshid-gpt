<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PurgeMediaAsset;
use App\Jobs\PurgeMediaAssetVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use RuntimeException;
use Tests\TestCase;

final class MediaLibraryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_image_upload_creates_scaled_responsive_derivatives_for_site_library(): void
    {
        [$owner, $tenantId] = $this->owner('media-responsive@example.com');

        $response = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('responsive.png', 2400, 1600)->mimeType('image/png'),
        ])->assertCreated();

        $assetId = (int) $response->json('asset.id');
        $derivatives = DB::table('site_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->where('status', 'ready')
            ->orderBy('variant')
            ->get()
            ->keyBy('variant');

        self::assertSame(['medium', 'small', 'thumbnail', 'thumbnail_list'], $derivatives->keys()->all());
        self::assertSame([960, 480, 320, 96], [
            (int) $derivatives['medium']->width,
            (int) $derivatives['small']->width,
            (int) $derivatives['thumbnail']->width,
            (int) $derivatives['thumbnail_list']->width,
        ]);

        foreach ($derivatives as $derivative) {
            self::assertSame('image/webp', $derivative->mime_type);
            self::assertSame('media_private', $derivative->storage_disk);
            self::assertSame('ready', $derivative->status);
            self::assertTrue(Storage::disk('media_private')->exists($derivative->storage_path));
            self::assertSame(
                $derivative->checksum_sha256,
                hash('sha256', Storage::disk('media_private')->get($derivative->storage_path)),
            );
        }

        $this->actingAs($owner)
            ->get('/api/v1/media/site/assets/'.$assetId.'/download?variant=thumbnail')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_user_thumbnail_delivery_remains_owner_scoped(): void
    {
        [$owner] = $this->owner('media-user-thumbnail-owner@example.com');
        [$other] = $this->owner('media-user-thumbnail-other@example.com');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('private-thumbnail.png', 1200, 800)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->actingAs($owner)
            ->get('/api/v1/media/user/assets/'.$assetId.'/download?variant=thumbnail')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp');

        $this->actingAs($other)
            ->getJson('/api/v1/media/user/assets/'.$assetId.'/download?variant=thumbnail')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'ASSET_NOT_FOUND');
    }

    public function test_owner_can_list_and_filter_all_user_media_in_their_tenant(): void
    {
        [$owner, $tenantId] = $this->owner('media-central-admin@example.com');

        $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('central-profile.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();

        $response = $this->actingAs($owner)->getJson('/api/v1/media/user/admin/assets?q=central-profile')
            ->assertOk()
            ->assertJsonPath('assets.total', 1)
            ->assertJsonPath('assets.data.0.owner_user_id', (int) $owner->id)
            ->assertJsonPath('assets.data.0.original_name', 'central-profile.png');

        $assetId = (int) $response->json('assets.data.0.id');
        self::assertSame($tenantId, (string) DB::table('user_media_assets')->where('id', $assetId)->value('tenant_id'));

        $this->actingAs($owner)->getJson('/api/v1/media/user/admin/assets/'.$assetId)
            ->assertOk()
            ->assertJsonPath('asset.id', $assetId)
            ->assertJsonPath('asset.owner_user_id', (int) $owner->id)
            ->assertJsonPath('known_references.total', 0)
            ->assertJsonStructure(['versions', 'derivatives', 'audit_events']);
    }

    public function test_media_owner_lookup_and_combined_site_and_admin_filters_are_scoped_to_the_tenant(): void
    {
        [$owner, $tenantId] = $this->owner('media-filter-owner@example.com');

        $siteUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('owner-filter.png', 120, 80)->mimeType('image/png'),
        ])->assertCreated();
        $siteAssetId = (int) $siteUpload->json('asset.id');

        $this->actingAs($owner)->getJson('/api/v1/media/site/owners?q=Media')
            ->assertOk()
            ->assertJsonFragment(['id' => (int) $owner->id, 'name' => 'Media Owner']);

        $siteFilters = http_build_query([
            'owner' => 'mine',
            'type' => 'image',
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'status' => 'ready',
            'min_size' => 1,
            'max_size' => 1000000,
        ]);
        $this->actingAs($owner)->getJson('/api/v1/media/site/assets?'.$siteFilters)
            ->assertOk()
            ->assertJsonPath('assets.total', 1)
            ->assertJsonPath('assets.data.0.id', $siteAssetId);

        $userUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('central-owner-filter.png', 120, 80)->mimeType('image/png'),
        ])->assertCreated();
        $userAssetId = (int) $userUpload->json('asset.id');

        $this->actingAs($owner)->getJson('/api/v1/media/user/admin/owners?q=Media')
            ->assertOk()
            ->assertJsonFragment(['id' => (int) $owner->id, 'name' => 'Media Owner']);

        $adminFilters = http_build_query([
            'owner_user_id' => (int) $owner->id,
            'type' => 'image',
            'from' => now()->toDateString(),
            'to' => now()->toDateString(),
            'status' => 'ready',
            'min_size' => 1,
            'max_size' => 1000000,
        ]);
        $this->actingAs($owner)->getJson('/api/v1/media/user/admin/assets?'.$adminFilters)
            ->assertOk()
            ->assertJsonPath('assets.total', 1)
            ->assertJsonPath('assets.data.0.id', $userAssetId);

        self::assertSame($tenantId, (string) DB::table('site_media_assets')->where('id', $siteAssetId)->value('tenant_id'));
    }

    public function test_upload_cleans_partial_canonical_writes_for_both_libraries(): void
    {
        [$owner] = $this->owner('media-partial-canonical-write@example.com');

        foreach (['site', 'user'] as $library) {
            $realDisk = Storage::disk('media_private');
            $disk = Mockery::mock($realDisk)->makePartial();
            $disk->shouldReceive('put')->once()->andReturnUsing(
                static function (string $path, mixed $contents, mixed $options = []) use ($realDisk): bool {
                    $realDisk->put($path, substr((string) $contents, 0, max(1, intdiv(strlen((string) $contents), 2))));

                    return false;
                },
            );
            Storage::getFacadeRoot()->set('media_private', $disk);

            $this->actingAs($owner)->postJson('/api/v1/media/'.$library.'/assets', [
                'file' => UploadedFile::fake()->createWithContent('partial-'.$library.'.txt', 'canonical payload that must not survive'),
            ])->assertStatus(500)->assertJsonPath('error.code', 'FILE_SAVE_FAILED');

            self::assertSame(0, DB::table($library.'_media_assets')->count());
            self::assertSame([], $realDisk->allFiles());
            Mockery::close();
            Storage::clearResolvedInstances();
            Storage::fake('media_private');
        }
    }

    public function test_upload_cleans_partial_derivative_writes_for_both_libraries(): void
    {
        [$owner] = $this->owner('media-partial-derivative-write@example.com');

        foreach (['site', 'user'] as $library) {
            $realDisk = Storage::disk('media_private');
            $disk = Mockery::mock($realDisk)->makePartial();
            $putCalls = 0;
            $disk->shouldReceive('put')->andReturnUsing(
                static function (string $path, mixed $contents, mixed $options = []) use ($realDisk, &$putCalls): bool {
                    $putCalls++;
                    if ($putCalls === 2) {
                        $realDisk->put($path, substr((string) $contents, 0, max(1, intdiv(strlen((string) $contents), 2))));

                        return false;
                    }

                    return $realDisk->put($path, $contents, $options);
                },
            );
            Storage::getFacadeRoot()->set('media_private', $disk);

            $this->actingAs($owner)->postJson('/api/v1/media/'.$library.'/assets', [
                'file' => UploadedFile::fake()->image('partial-derivative-'.$library.'.png', 2400, 1600)->mimeType('image/png'),
            ])->assertStatus(500)->assertJsonPath('error.code', 'FILE_SAVE_FAILED');

            self::assertSame(0, DB::table($library.'_media_assets')->count());
            self::assertSame(0, DB::table($library.'_media_derivatives')->count());
            self::assertSame([], $realDisk->allFiles());
            Mockery::close();
            Storage::clearResolvedInstances();
            Storage::fake('media_private');
        }
    }

    public function test_replace_cleans_partial_new_file_and_snapshot_and_preserves_original_for_both_libraries(): void
    {
        [$owner] = $this->owner('media-partial-replace-write@example.com');

        foreach (['site', 'user'] as $library) {
            $upload = $this->actingAs($owner)->postJson('/api/v1/media/'.$library.'/assets', [
                'file' => UploadedFile::fake()->createWithContent('replace-source-'.$library.'.txt', 'original immutable payload'),
            ])->assertCreated();
            $assetId = (int) $upload->json('asset.id');
            $table = $library.'_media_assets';
            $versionTable = $library.'_media_asset_versions';
            $before = DB::table($table)->where('id', $assetId)->first();
            self::assertNotNull($before);
            $realDisk = Storage::disk('media_private');
            $beforeFiles = $realDisk->allFiles();
            $disk = Mockery::mock($realDisk)->makePartial();
            $disk->shouldReceive('put')->once()->andReturnUsing(
                static function (string $path, mixed $contents, mixed $options = []) use ($realDisk): bool {
                    $realDisk->put($path, substr((string) $contents, 0, max(1, intdiv(strlen((string) $contents), 2))));

                    return false;
                },
            );
            Storage::getFacadeRoot()->set('media_private', $disk);

            $this->postJson('/api/v1/media/'.$library.'/assets/'.$assetId.'/versions', [
                'file' => UploadedFile::fake()->createWithContent('replace-target-'.$library.'.txt', 'replacement payload must not survive'),
            ])->assertStatus(409)->assertJsonPath('error.code', 'VERSION_REPLACE_FAILED');

            $after = DB::table($table)->where('id', $assetId)->first();
            self::assertNotNull($after);
            self::assertSame($before->original_path, $after->original_path);
            self::assertSame($before->checksum_sha256, $after->checksum_sha256);
            self::assertSame(0, DB::table($versionTable)->where('asset_id', $assetId)->count());
            self::assertSame($beforeFiles, $realDisk->allFiles());
            Mockery::close();
            Storage::clearResolvedInstances();
            Storage::fake('media_private');
        }
    }

    public function test_bulk_user_media_transfer_preserves_original_owner_and_distinguishes_copy_from_move(): void
    {
        [$owner, $tenantId] = $this->owner('media-bulk-transfer-owner@example.com');

        $copyUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('owner-copy.txt', 'copy payload'),
        ])->assertCreated();
        $moveUpload = $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('owner-move.txt', 'move payload'),
        ])->assertCreated();

        $copyId = (int) $copyUpload->json('asset.id');
        $moveId = (int) $moveUpload->json('asset.id');
        $ownerId = (int) $owner->id;

        $this->postJson('/api/v1/media/user/assets/bulk-transfer-to-site', [
            'asset_ids' => [$copyId],
            'source_owner_user_id' => $ownerId,
            'operation' => 'copy',
            'folder_id' => null,
        ])->assertOk()->assertJsonPath('summary.succeeded', 1)
            ->assertJsonPath('results.0.status', 'success');

        self::assertDatabaseHas('user_media_assets', ['id' => $copyId, 'owner_user_id' => $ownerId]);
        $copied = DB::table('site_media_assets')->where('tenant_id', $tenantId)
            ->where('uploaded_by_user_id', $ownerId)->where('original_name', 'owner-copy.txt')->first();
        self::assertNotNull($copied);
        $copiedMetadata = json_decode((string) $copied->metadata, true);
        self::assertSame($ownerId, $copiedMetadata['transferred_from']['original_owner_user_id'] ?? null);
        self::assertSame($ownerId, $copiedMetadata['transferred_from']['operation_actor_user_id'] ?? null);

        $this->postJson('/api/v1/media/user/assets/bulk-transfer-to-site', [
            'asset_ids' => [$moveId],
            'source_owner_user_id' => $ownerId,
            'operation' => 'move',
            'folder_id' => null,
        ])->assertOk()->assertJsonPath('summary.succeeded', 1)
            ->assertJsonPath('results.0.status', 'success');

        self::assertDatabaseMissing('user_media_assets', ['id' => $moveId]);
        $moveAudit = DB::table('user_media_audit_events')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $ownerId)
            ->where('action', 'asset.transferred_to_site_media')
            ->orderByDesc('id')
            ->first();
        self::assertNotNull($moveAudit);
        $moveAuditMetadata = json_decode((string) $moveAudit->metadata, true);
        self::assertSame($moveId, $moveAuditMetadata['source_asset_id'] ?? null);
        self::assertSame($ownerId, $moveAuditMetadata['original_owner_user_id'] ?? null);
        $moved = DB::table('site_media_assets')->where('tenant_id', $tenantId)
            ->where('uploaded_by_user_id', $ownerId)->where('original_name', 'owner-move.txt')->first();
        self::assertNotNull($moved);
        $movedMetadata = json_decode((string) $moved->metadata, true);
        self::assertSame($ownerId, $movedMetadata['transferred_from']['original_owner_user_id'] ?? null);

        self::assertSame(0, DB::table('outbox_messages')
            ->where('event_type', 'user_media.asset.transferred_to_site')
            ->count());
        self::assertSame(2, DB::table('outbox_messages')
            ->where('event_type', 'user_media.bulk_operation.completed')
            ->count());
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }

    public function test_site_version_delete_keeps_last_valid_revision_and_retains_deleted_file_for_30_days(): void
    {
        [$owner, $tenantId] = $this->owner('media-version-delete@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('version.txt', 'revision one'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('version.txt', 'revision two'),
        ])->assertOk();
        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('version.txt', 'revision three'),
        ])->assertOk();

        $history = $this->getJson('/api/v1/media/site/assets/'.$assetId.'/versions')->assertOk();
        $versions = $history->json('versions');
        self::assertCount(2, $versions);
        $target = $versions[0];
        $targetRow = DB::table('site_media_asset_versions')->where('id', $target['id'])->first();
        self::assertNotNull($targetRow);
        $disk = Storage::disk((string) $targetRow->storage_disk);
        $contents = $disk->get((string) $targetRow->original_path);
        self::assertSame($targetRow->checksum_sha256, hash('sha256', $contents));

        Queue::fake();
        $this->deleteJson('/api/v1/media/site/assets/'.$assetId.'/versions/'.$target['id'])
            ->assertAccepted()
            ->assertJsonPath('retention_days', 30);

        $deleted = DB::table('site_media_asset_versions')->where('id', $target['id'])->first();
        self::assertNotNull($deleted->deleted_at);
        self::assertSame(
            now()->addDays(30)->toDateString(),
            (new \DateTimeImmutable((string) $deleted->purge_after))->format('Y-m-d'),
        );
        self::assertTrue($disk->exists((string) $targetRow->original_path));
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.version_delete_scheduled',
        ]);
        Queue::assertPushed(PurgeMediaAssetVersion::class);

        $remaining = $this->getJson('/api/v1/media/site/assets/'.$assetId.'/versions')->assertOk();
        self::assertCount(1, $remaining->json('versions'));
        $lastId = (int) $remaining->json('versions.0.id');
        $this->deleteJson('/api/v1/media/site/assets/'.$assetId.'/versions/'.$lastId)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'VERSION_DELETE_LAST_VALID');
    }

    public function test_user_version_delete_is_owner_scoped_and_uses_its_own_permission(): void
    {
        [$owner] = $this->owner('media-user-version-delete@example.com');
        [$other] = $this->owner('media-user-version-delete-other@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('user-version.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $this->postJson('/api/v1/media/user/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('user-version-two.png', 65, 64)->mimeType('image/png'),
        ])->assertOk();
        $this->postJson('/api/v1/media/user/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('user-version-three.png', 66, 64)->mimeType('image/png'),
        ])->assertOk();
        $history = $this->getJson('/api/v1/media/user/assets/'.$assetId.'/versions')->assertOk();
        $versionId = (int) $history->json('versions.0.id');

        $this->actingAs($other)->deleteJson('/api/v1/media/user/assets/'.$assetId.'/versions/'.$versionId)->assertNotFound();
        Queue::fake();
        $this->actingAs($owner)->deleteJson('/api/v1/media/user/assets/'.$assetId.'/versions/'.$versionId)
            ->assertAccepted();
        self::assertDatabaseHas('user_media_audit_events', [
            'asset_id' => $assetId,
            'action' => 'asset.version_delete_scheduled',
        ]);
    }

    public function test_site_and_user_version_delete_permissions_are_independent(): void
    {
        [$owner, $tenantId] = $this->owner('media-version-permissions@example.com');

        $siteUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site.txt', 'site revision one'),
        ])->assertCreated();
        $siteAssetId = (int) $siteUpload->json('asset.id');
        $this->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('site.txt', 'site revision two'),
        ])->assertOk();
        $this->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('site.txt', 'site revision three'),
        ])->assertOk();
        $siteVersionId = (int) $this->getJson('/api/v1/media/site/assets/'.$siteAssetId.'/versions')->json('versions.0.id');

        $userUpload = $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('member-user.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated()->assertJsonPath('asset.mime_type', 'image/webp');
        $userAssetId = (int) $userUpload->json('asset.id');

        $this->postJson('/api/v1/media/user/assets/'.$userAssetId.'/versions', [
            'file' => UploadedFile::fake()->image('member-user-two.png', 65, 64)->mimeType('image/png'),
        ])->assertOk()->assertJsonPath('asset.mime_type', 'image/webp');
        $this->postJson('/api/v1/media/user/assets/'.$userAssetId.'/versions', [
            'file' => UploadedFile::fake()->image('member-user-three.png', 66, 64)->mimeType('image/png'),
        ])->assertOk()->assertJsonPath('asset.mime_type', 'image/webp');
        $userVersionId = (int) $this->getJson('/api/v1/media/user/assets/'.$userAssetId.'/versions')->json('versions.0.id');

        $asset = DB::table('user_media_assets')->where('id', $userAssetId)->first();
        self::assertNotNull($asset);
        self::assertSame('image/webp', $asset->mime_type);
        self::assertSame('image/png', json_decode((string) $asset->metadata, true)['source_mime_type']);
        $storedContents = Storage::disk('media_private')->get((string) $asset->original_path);
        self::assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->buffer($storedContents));
        self::assertSame(hash('sha256', $storedContents), $asset->checksum_sha256);

        $member = User::factory()->create(['name' => 'Version Permission Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Give this fixture to the member so the test exercises permission separation
        // without bypassing the User Media owner scope in the application.
        DB::table('user_media_assets')->where('id', $userAssetId)->update(['owner_user_id' => $member->id]);
        DB::table('user_media_asset_versions')->where('asset_id', $userAssetId)->update(['owner_user_id' => $member->id]);

        $sitePermissionId = DB::table('identity_permissions')->where('key', 'site_media.assets.versions.delete')->value('id');
        $userPermissionId = DB::table('identity_permissions')->where('key', 'user_media.assets.versions.delete')->value('id');
        self::assertNotNull($sitePermissionId);
        self::assertNotNull($userPermissionId);
        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'permission_id' => $sitePermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Queue::fake();
        $this->actingAs($member)
            ->deleteJson('/api/v1/media/site/assets/'.$siteAssetId.'/versions/'.$siteVersionId)
            ->assertAccepted();
        $this->deleteJson('/api/v1/media/user/assets/'.$userAssetId.'/versions/'.$userVersionId)
            ->assertForbidden();

        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'permission_id' => $userPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->deleteJson('/api/v1/media/user/assets/'.$userAssetId.'/versions/'.$userVersionId)
            ->assertAccepted();
    }

    public function test_site_asset_version_history_replace_and_restore_preserve_every_revision(): void
    {
        [$owner, $tenantId] = $this->owner('media-version-history@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'original revision'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'second revision'),
        ])->assertOk()->assertJsonPath('current_version', 2);

        $history = $this->getJson('/api/v1/media/site/assets/'.$assetId.'/versions')->assertOk();
        $history->assertJsonPath('current_version.version_number', 2)
            ->assertJsonPath('versions.0.version_number', 1);
        $versionId = (int) $history->json('versions.0.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions/'.$versionId.'/restore')
            ->assertOk()->assertJsonPath('current_version', 3);

        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        self::assertSame(hash('sha256', 'original revision'), $asset->checksum_sha256);
        self::assertSame('original revision', Storage::disk('media_private')->get((string) $asset->original_path));
        self::assertDatabaseHas('site_media_asset_versions', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_number' => 2,
            'checksum_sha256' => hash('sha256', 'second revision'),
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.version_created',
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.version_restored',
        ]);
    }

    public function test_user_asset_version_history_is_owner_scoped_and_missing_version_cannot_be_restored(): void
    {
        [$owner] = $this->owner('media-version-owner@example.com');
        [$other] = $this->owner('media-version-other@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('profile.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->actingAs($other)->getJson('/api/v1/media/user/assets/'.$assetId.'/versions')->assertNotFound();
        $this->actingAs($owner)->postJson('/api/v1/media/user/assets/'.$assetId.'/versions/999999/restore')
            ->assertNotFound()->assertJsonPath('error.code', 'VERSION_NOT_FOUND');
    }

    public function test_bulk_media_routes_accept_distinct_ids_and_return_per_asset_results(): void
    {
        Queue::fake([PurgeMediaAsset::class]);

        [$owner] = $this->owner('media-bulk-routes@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('bulk-route.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/site/assets/bulk-delete', [
            'asset_ids' => [$assetId, $assetId],
        ])->assertStatus(422)->assertJsonPath('error.code', 'MEDIA_VALIDATION_FAILED');

        $this->postJson('/api/v1/media/site/assets/bulk-delete', [
            'asset_ids' => [$assetId],
        ])->assertOk()->assertJsonPath('summary.succeeded', 1)
            ->assertJsonPath('results.0.status', 'success');

        $this->postJson('/api/v1/media/site/assets/bulk-restore', [
            'asset_ids' => [$assetId],
        ])->assertOk()->assertJsonPath('summary.succeeded', 1);
    }

    public function test_bulk_delete_reports_partial_failure_and_move_records_audit(): void
    {
        Queue::fake([PurgeMediaAsset::class]);

        [$owner, $tenantId] = $this->owner('media-bulk-partial@example.com');
        $first = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('bulk-free.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $second = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('bulk-used.jpg', 65, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $firstId = (int) $first->json('asset.id');
        $secondId = (int) $second->json('asset.id');

        DB::table('site_media_usages')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $secondId,
            'content_type' => 'content_page',
            'content_id' => '9003',
            'usage_key' => 'body',
            'alt_override' => null,
            'alt_override_set' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/media/site/assets/bulk-delete', [
            'asset_ids' => [$firstId, $secondId],
        ])->assertStatus(207)
            ->assertJsonPath('summary.succeeded', 1)
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('results.1.code', 'ASSET_IN_USE');
        self::assertSoftDeleted('site_media_assets', ['id' => $firstId]);
        self::assertDatabaseHas('site_media_assets', ['id' => $secondId, 'deleted_at' => null]);

        $this->postJson('/api/v1/media/site/assets/bulk-restore', [
            'asset_ids' => [$firstId],
        ])->assertOk()->assertJsonPath('summary.succeeded', 1);

        $folder = $this->postJson('/api/v1/media/site/folders', ['name' => 'Bulk folder'])->assertCreated();
        $folderId = (int) $folder->json('folder.id');
        $this->postJson('/api/v1/media/site/assets/bulk-move', [
            'asset_ids' => [$firstId],
            'folder_id' => $folderId,
        ])->assertOk()->assertJsonPath('summary.succeeded', 1);
        self::assertDatabaseHas('site_media_assets', ['id' => $firstId, 'folder_id' => $folderId]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $firstId,
            'action' => 'asset.moved',
        ]);
    }

    public function test_owner_can_upload_list_download_update_and_soft_delete_a_private_image(): void
    {
        [$owner, $tenantId] = $this->owner('media-owner@example.com');
        $image = UploadedFile::fake()->image('profile.jpg', 64, 48)->mimeType('image/jpeg');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => $image,
            'alt' => 'نمونه تصویر',
        ])->assertCreated()->assertJsonPath('message', 'فایل با موفقیت بارگذاری شد.')
            ->assertJsonPath('asset.mime_type', 'image/webp')
            ->assertJsonPath('asset.extension', 'webp');

        $id = (int) $upload->json('asset.id');
        $this->getJson('/api/v1/media/site/assets')->assertOk()->assertJsonPath('assets.data.0.id', $id);
        $download = $this->get('/api/v1/media/site/assets/'.$id.'/download')->assertOk();
        self::assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        self::assertSame('noindex, nofollow, noarchive', $download->headers->get('X-Robots-Tag'));
        $this->patchJson('/api/v1/media/site/assets/'.$id, ['alt' => 'متن جایگزین جدید'])->assertOk()->assertJsonPath('asset.alt', 'متن جایگزین جدید');
        $this->deleteJson('/api/v1/media/site/assets/'.$id)->assertOk();
        $this->getJson('/api/v1/media/site/assets')->assertOk()->assertJsonCount(0, 'assets.data');
        $this->postJson('/api/v1/media/site/assets/'.$id.'/restore')->assertOk();
        self::assertEqualsCanonicalizing(
            ['asset.uploaded', 'asset.downloaded', 'asset.updated', 'asset.deleted', 'asset.restored'],
            DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->pluck('action')->all(),
        );
    }

    public function test_user_media_is_private_to_the_owner(): void
    {
        [$first] = $this->owner('media-first@example.com');
        [$second] = $this->owner('media-second@example.com');
        $this->actingAs($first)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('profile.png', 64, 48)->mimeType('image/png'),
        ])->assertCreated();

        $id = (int) $this->getJson('/api/v1/media/user/assets')->json('assets.data.0.id');
        $this->actingAs($second)->getJson('/api/v1/media/user/assets')->assertOk()->assertJsonCount(0, 'assets.data');
        $this->actingAs($second)->get('/api/v1/media/user/assets/'.$id.'/download')->assertNotFound();
    }

    public function test_media_validation_errors_use_the_shared_error_envelope(): void
    {
        [$owner] = $this->owner('media-validation-envelope@example.com');

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'MEDIA_VALIDATION_FAILED')
            ->assertJsonPath('error.message', 'اطلاعات ارسال‌شده معتبر نیست.')
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id', 'fields']]);
    }

    public function test_upload_rejects_unsupported_svg_and_oversized_files(): void
    {
        [$owner] = $this->owner('media-validation@example.com');
        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        ])->assertStatus(415)->assertJsonPath('error.code', 'FILE_REJECTED_SECURITY');

        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->create('large.pdf', 12000, 'application/pdf'),
        ])->assertStatus(413)->assertJsonPath('error.code', 'FILE_TOO_LARGE');
    }

    public function test_upload_idempotency_key_does_not_create_duplicate_assets(): void
    {
        [$owner] = $this->owner('media-idempotent@example.com');
        $payload = ['file' => UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF")];
        $this->actingAs($owner)->withHeader('Idempotency-Key', 'request-key-0001')->postJson('/api/v1/media/site/assets', $payload)->assertCreated();
        $this->withHeader('Idempotency-Key', 'request-key-0001')->postJson('/api/v1/media/site/assets', $payload)->assertOk();
        $differentPdf = implode(PHP_EOL, ['%PDF-1.4', '2 0 obj', '<<>>', 'endobj', '%%EOF']);
        $differentPayload = ['file' => UploadedFile::fake()->createWithContent('different.pdf', $differentPdf)];
        $this->withHeader('Idempotency-Key', 'request-key-0001')
            ->postJson('/api/v1/media/site/assets', $differentPayload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->getJson('/api/v1/media/site/assets')->assertJsonCount(1, 'assets.data');
    }

    public function test_user_media_gallery_does_not_expose_folder_management_or_folder_assignment(): void
    {
        [$owner] = $this->owner('media-folder@example.com');

        $this->actingAs($owner)->getJson('/api/v1/media/user/folders')->assertNotFound();
        $this->postJson('/api/v1/media/user/folders', [
            'name' => 'کلاس ریاضی',
            'context_type' => 'class',
            'context_id' => 'class-01',
        ])->assertNotFound();

        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('class-image.png', 64, 48)->mimeType('image/png'),
            'folder_id' => 1,
        ])->assertStatus(422)->assertJsonPath('error.code', 'USER_MEDIA_FOLDERS_DISABLED');

        $this->getJson('/api/v1/media/user/assets?folder_id=1')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'USER_MEDIA_FOLDERS_DISABLED');
    }

    public function test_media_routes_enforce_library_specific_permissions_and_separate_read_from_write(): void
    {
        [, $tenantId] = $this->owner('media-permissions@example.com');
        $member = User::factory()->create(['name' => 'Media Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)->getJson('/api/v1/media/site/assets')->assertForbidden();
        $this->getJson('/api/v1/media/user/assets')->assertForbidden();
        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('report.txt', 'media content'),
        ])->assertForbidden();
        $this->patchJson('/api/v1/media/site/settings', ['max_file_bytes' => 2048])->assertForbidden();

        $viewPermissionId = DB::table('identity_permissions')->where('key', 'site_media.assets.view')->value('id');
        self::assertNotNull($viewPermissionId);

        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'permission_id' => $viewPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/media/site/assets')->assertOk();
        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('report.txt', 'media content'),
        ])->assertForbidden();
        $this->patchJson('/api/v1/media/site/settings', ['max_file_bytes' => 2048])->assertForbidden();
    }

    public function test_image_upload_stores_only_final_webp_and_reuses_exact_source_duplicates(): void
    {
        [$owner] = $this->owner('media-webp-dedup@example.com');
        $image = UploadedFile::fake()->image('duplicate.jpg', 64, 48)->mimeType('image/jpeg');
        $sourceBytes = file_get_contents($image->getPathname());
        self::assertIsString($sourceBytes);

        $first = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => $image,
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'image/webp')
            ->assertJsonPath('asset.extension', 'webp');

        $assetId = (int) $first->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        self::assertStringNotContainsString('/originals/', (string) $asset->original_path);

        $storedBytes = Storage::disk('media_private')->get((string) $asset->original_path);
        self::assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->buffer($storedBytes));
        self::assertSame(hash('sha256', $sourceBytes), $asset->source_checksum_sha256);
        self::assertSame(hash('sha256', $storedBytes), $asset->checksum_sha256);
        self::assertSame(strlen($storedBytes), (int) $asset->byte_size);
        self::assertSame(strlen($sourceBytes), (int) $asset->source_byte_size);

        $download = $this->get('/api/v1/media/site/assets/'.$assetId.'/download')->assertOk();
        self::assertSame('image/webp', $download->headers->get('Content-Type'));
        self::assertSame('noindex, nofollow, noarchive', $download->headers->get('X-Robots-Tag'));
        self::assertDatabaseMissing('site_media_derivatives', ['asset_id' => $assetId, 'variant' => 'webp']);

        $renamedCopy = UploadedFile::fake()->createWithContent('renamed-copy.jpg', $sourceBytes);
        $this->postJson('/api/v1/media/site/assets', [
            'file' => $renamedCopy,
        ])->assertOk()
            ->assertJsonPath('duplicate', true)
            ->assertJsonPath('asset.id', $assetId);

        self::assertSame(1, DB::table('site_media_assets')->where('tenant_id', $asset->tenant_id)->count());
        self::assertSame(0, DB::table('site_media_derivatives')->where('asset_id', $assetId)->where('variant', 'webp')->count());
        self::assertSame(1, count(Storage::disk('media_private')->allFiles()));
    }

    public function test_alt_text_is_saved_per_usage_with_previous_h1_and_manual_modes(): void
    {
        [$owner, $tenantId] = $this->owner('media-alt-modes@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('alt-image.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $pages = app(ContentPageRepository::class);
        $firstPage = $pages->save(new ContentPage(null, $tenantId, 'عنوان صفحه اول', 'alt-page-one', [['type' => 'text', 'data' => []]], 'draft'));
        $secondPage = $pages->save(new ContentPage(null, $tenantId, 'عنوان صفحه دوم', 'alt-page-two', [['type' => 'text', 'data' => []]], 'draft'));
        $thirdPage = $pages->save(new ContentPage(null, $tenantId, 'عنوان صفحه سوم', 'alt-page-three', [['type' => 'text', 'data' => []]], 'draft'));

        $first = $this->postJson('/api/v1/media/site/assets/'.$assetId.'/usages/alt', [
            'content_type' => 'content_page',
            'content_id' => $firstPage->id,
            'alt_mode' => 'h1',
        ])->assertOk()->assertJsonPath('usage.alt', 'عنوان صفحه اول');
        $firstUsageId = (int) $first->json('usage.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/usages/alt', [
            'content_type' => 'content_page',
            'content_id' => $secondPage->id,
            'alt_mode' => 'previous',
            'previous_usage_id' => $firstUsageId,
        ])->assertOk()->assertJsonPath('usage.alt', 'عنوان صفحه اول');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/usages/alt', [
            'content_type' => 'content_page',
            'content_id' => $thirdPage->id,
            'alt_mode' => 'manual',
            'alt' => 'توضیح دستی مستقل برای این محل استفاده',
        ])->assertOk()->assertJsonPath('usage.alt', 'توضیح دستی مستقل برای این محل استفاده');

        $history = $this->getJson('/api/v1/media/site/assets/'.$assetId.'/usages')
            ->assertOk()
            ->assertJsonPath('asset_id', $assetId)
            ->assertJsonPath('reused', true)
            ->assertJsonPath('previous_alt', 'توضیح دستی مستقل برای این محل استفاده');

        self::assertCount(3, $history->json('usages'));
        self::assertSame(3, DB::table('site_media_usages')->where('tenant_id', $tenantId)->where('asset_id', $assetId)->count());
        self::assertSame(3, DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->where('action', 'asset.alt_usage_updated')->count());
    }

    public function test_site_image_replacement_is_blocked_when_multiple_active_usages_exist(): void
    {
        [$owner, $tenantId] = $this->owner('media-multiple-usages-block@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('shared-image.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $pages = app(ContentPageRepository::class);
        $firstPage = $pages->save(new ContentPage(null, $tenantId, 'صفحه اول', 'shared-image-first', [['type' => 'text', 'data' => []]], 'draft'));
        $secondPage = $pages->save(new ContentPage(null, $tenantId, 'صفحه دوم', 'shared-image-second', [['type' => 'text', 'data' => []]], 'draft'));

        foreach ([$firstPage, $secondPage] as $page) {
            $this->postJson('/api/v1/media/site/assets/'.$assetId.'/usages/alt', [
                'content_type' => 'content_page',
                'content_id' => $page->id,
                'alt_mode' => 'h1',
            ])->assertOk();
        }

        $before = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($before);

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('replacement.jpg', 80, 60)->mimeType('image/jpeg'),
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'ASSET_IMAGE_EDIT_BLOCKED_MULTIPLE_USAGES')
            ->assertJsonPath('error.usage_count', 2)
            ->assertJsonPath('error.recommended_action', 'save_and_copy');

        $after = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($after);
        self::assertSame($before->original_path, $after->original_path);
        self::assertSame($before->checksum_sha256, $after->checksum_sha256);
        self::assertSame(0, DB::table('site_media_asset_versions')->where('asset_id', $assetId)->count());
    }

    public function test_site_image_replacement_remains_allowed_with_one_active_usage(): void
    {
        [$owner, $tenantId] = $this->owner('media-single-usage-edit@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('single-use.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $page = app(ContentPageRepository::class)->save(
            new ContentPage(null, $tenantId, 'صفحه مستقل', 'single-image-page', [['type' => 'text', 'data' => []]], 'draft'),
        );
        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/usages/alt', [
            'content_type' => 'content_page',
            'content_id' => $page->id,
            'alt_mode' => 'h1',
        ])->assertOk();

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('single-use-replacement.jpg', 80, 60)->mimeType('image/jpeg'),
        ])->assertOk()->assertJsonPath('current_version', 2);

        self::assertSame(1, DB::table('site_media_asset_versions')->where('asset_id', $assetId)->count());
    }

    public function test_alt_h1_lookup_cannot_cross_account_boundaries(): void
    {
        [$firstOwner, $firstTenant] = $this->owner('media-alt-tenant-one@example.com');
        [$secondOwner, $secondTenant] = $this->owner('media-alt-tenant-two@example.com');
        $page = app(ContentPageRepository::class)->save(
            new ContentPage(null, $secondTenant, 'عنوان متعلق به حساب دیگر', 'other-tenant-alt-page', [['type' => 'text', 'data' => []]], 'draft'),
        );
        $upload = $this->actingAs($firstOwner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('tenant-alt.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/usages/alt', [
            'content_type' => 'content_page',
            'content_id' => $page->id,
            'alt_mode' => 'h1',
        ])->assertNotFound();

        self::assertSame(0, DB::table('site_media_usages')->where('tenant_id', $firstTenant)->where('asset_id', $assetId)->count());
    }

    public function test_user_media_upload_obeys_owner_scoped_format_size_and_ppi_settings(): void
    {
        [$owner] = $this->owner('media-user-policy@example.com');

        $this->actingAs($owner)->patchJson('/api/v1/media/user/settings', [
            'allowed_mimes' => ['application/pdf'],
            'max_file_bytes' => 10485760,
            'max_document_bytes' => 10485760,
            'max_image_bytes' => 10485760,
            'min_image_ppi' => 1,
            'max_image_ppi' => 600,
        ])->assertOk()
            ->assertJsonPath('settings.allowed_mimes.0', 'application/pdf');

        $pdf = implode(PHP_EOL, ['%PDF-1.4', '1 0 obj', '<<>>', 'endobj', '%%EOF']);
        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('notes.pdf', $pdf),
        ])->assertCreated()->assertJsonPath('asset.mime_type', 'application/pdf');

        $this->patchJson('/api/v1/media/user/settings', [
            'max_file_bytes' => 1024,
            'max_document_bytes' => 10485760,
        ])->assertOk();
        $largePdf = '%PDF-1.4'.PHP_EOL.str_repeat('x', 2048).PHP_EOL.'%%EOF';
        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('large-notes.pdf', $largePdf),
        ])->assertStatus(413)->assertJsonPath('error.code', 'FILE_TOO_LARGE');

        $this->patchJson('/api/v1/media/user/settings', [
            'allowed_mimes' => ['image/jpeg'],
            'max_file_bytes' => 10485760,
            'max_image_bytes' => 10485760,
        ])->assertOk();
        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('blocked.png', 64, 64)->mimeType('image/png'),
        ])->assertStatus(415)->assertJsonPath('error.code', 'FILE_TYPE_NOT_ALLOWED');

        self::assertTrue(class_exists(\Imagick::class), 'Imagick is required for image PPI validation.');
        $jpegPath = tempnam(sys_get_temp_dir(), 'arshida-ppi-');
        self::assertNotFalse($jpegPath);
        $jpeg = new \Imagick;
        $jpeg->newImage(16, 16, new \ImagickPixel('white'));
        $jpeg->setImageFormat('jpeg');
        $jpeg->setImageResolution(300, 300);
        $jpeg->setImageUnits(\Imagick::RESOLUTION_PIXELSPERINCH);
        $jpeg->writeImage($jpegPath);
        $jpeg->clear();
        $jpeg->destroy();
        $jpegBytes = file_get_contents($jpegPath);
        unlink($jpegPath);
        self::assertIsString($jpegBytes);

        $this->patchJson('/api/v1/media/user/settings', [
            'allowed_mimes' => ['image/jpeg'],
            'min_image_ppi' => 250,
            'max_image_ppi' => 600,
        ])->assertOk();
        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('high-ppi.jpg', $jpegBytes),
        ])->assertCreated()->assertJsonPath('asset.mime_type', 'image/webp');
    }

    public function test_animated_gif_upload_preserves_all_frames_delays_and_infinite_loop_in_webp(): void
    {
        self::assertTrue(class_exists(\Imagick::class), 'Imagick is required for animated WebP conversion.');

        [$owner] = $this->owner('media-animated-gif@example.com');
        $gifPath = tempnam(sys_get_temp_dir(), 'arshida-gif-');
        self::assertNotFalse($gifPath);

        $gif = new \Imagick;
        for ($frameIndex = 0; $frameIndex < 150; $frameIndex++) {
            $color = sprintf('#%02x%02x%02x', $frameIndex, ($frameIndex * 7) % 256, ($frameIndex * 13) % 256);
            $frame = new \Imagick;
            $frame->newImage(2, 2, new \ImagickPixel($color));
            $frame->setImageFormat('gif');
            $frame->setImageDelay(5);
            $gif->addImage($frame);
            $frame->clear();
            $frame->destroy();
        }
        $gif->setImageIterations(0);
        $gif->writeImages($gifPath, true);
        $gif->clear();
        $gif->destroy();

        $gifBytes = file_get_contents($gifPath);
        unlink($gifPath);
        self::assertIsString($gifBytes);

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('animated.gif', $gifBytes),
        ]);
        self::assertSame(201, $upload->status(), $upload->getContent());
        $upload->assertJsonPath('asset.mime_type', 'image/webp')
            ->assertJsonPath('asset.extension', 'webp');

        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        $webpBytes = Storage::disk('media_private')->get((string) $asset->original_path);
        self::assertSame(150, substr_count($webpBytes, 'ANMF'));
        self::assertStringContainsString('ANIM', $webpBytes);

        $webp = new \Imagick;
        $webp->readImageBlob($webpBytes);
        self::assertSame(150, $webp->getNumberImages());
        self::assertSame(0, $webp->getImageIterations());

        $delays = [];
        foreach ($webp as $frame) {
            $delays[] = $frame->getImageDelay();
        }
        self::assertCount(150, $delays);
        self::assertSame(5, $delays[0]);
        self::assertSame(5, $delays[149]);

        $webp->clear();
        $webp->destroy();
    }

    public function test_permanent_purge_is_queued_after_the_configured_retention_period(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-scheduled@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('purge-me.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        Queue::fake();
        $this->deleteJson('/api/v1/media/site/assets/'.$assetId.'/purge')->assertNotFound();
        $this->deleteJson('/api/v1/media/site/assets/'.$assetId)->assertOk();

        $response = $this->deleteJson('/api/v1/media/site/assets/'.$assetId.'/purge')
            ->assertAccepted()
            ->assertJsonPath('message', 'درخواست حذف دائمی ثبت شد و پس از پایان دوره نگهداری اجرا می‌شود.');

        $scheduledAt = strtotime((string) $response->json('purge_scheduled_at'));
        self::assertNotFalse($scheduledAt);
        self::assertGreaterThan(now()->timestamp, $scheduledAt);
        Queue::assertPushed(PurgeMediaAsset::class, static fn (PurgeMediaAsset $job): bool => (
            $job->library === 'site'
            && $job->tenantId === $tenantId
            && $job->ownerUserId === (int) $owner->id
            && $job->assetId === $assetId
        ));
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.purge_scheduled',
        ]);
    }

    public function test_crop_preserves_requested_landscape_and_portrait_dimensions(): void
    {
        if (! class_exists('Imagick')) {
            self::markTestSkipped('Imagick is required for media image operations.');
        }

        [$owner] = $this->owner('media-crop-aspect-ratios@example.com');

        foreach ([
            ['name' => 'landscape-crop.png', 'source_width' => 1200, 'source_height' => 900, 'width' => 640, 'height' => 360],
            ['name' => 'portrait-crop.png', 'source_width' => 1100, 'source_height' => 850, 'width' => 360, 'height' => 640],
        ] as $case) {
            $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
                'file' => UploadedFile::fake()->image($case['name'], $case['source_width'], $case['source_height'])->mimeType('image/png'),
            ])->assertCreated();
            $assetId = (int) $upload->json('asset.id');

            $this->postJson('/api/v1/media/site/assets/'.$assetId.'/crop', [
                'x' => 0,
                'y' => 0,
                'width' => $case['width'],
                'height' => $case['height'],
                'operation' => 'save',
            ])->assertOk()
                ->assertJsonPath('width', $case['width'])
                ->assertJsonPath('height', $case['height']);

            $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
            self::assertNotNull($asset);
            self::assertSame($case['width'], (int) $asset->width);
            self::assertSame($case['height'], (int) $asset->height);
        }
    }

    public function test_crop_rejection_uses_the_media_error_envelope_without_leaking_internal_errors(): void
    {
        if (! class_exists('Imagick')) {
            self::markTestSkipped('Imagick is required for media image operations.');
        }

        [$owner] = $this->owner('media-crop-error-envelope@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('crop-source.png', 64, 48)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/crop', [
            'x' => 60,
            'y' => 0,
            'width' => 10,
            'height' => 10,
            'operation' => 'save',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'MEDIA_IMAGE_OPERATION_REJECTED')
            ->assertJsonPath('error.message', 'محدوده برش خارج از ابعاد تصویر است.');
    }

    public function test_purge_job_removes_original_version_and_derivative_files_after_retention(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-files@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('purge-files.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);

        $versionPath = 'site-media/'.$tenantId.'/versions/purge-version.webp';
        $derivativePath = 'site-media/'.$tenantId.'/derivatives/purge-thumbnail.webp';
        Storage::disk('media_private')->put($versionPath, 'version-bytes');
        Storage::disk('media_private')->put($derivativePath, 'derivative-bytes');
        $versionId = DB::table('site_media_asset_versions')->insertGetId([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_number' => 2,
            'storage_disk' => 'media_private',
            'original_path' => $versionPath,
            'checksum_sha256' => hash('sha256', 'version-bytes'),
            'byte_size' => strlen('version-bytes'),
            'created_by_user_id' => $owner->id,
            'created_at' => now(),
        ]);
        DB::table('site_media_derivatives')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_id' => $versionId,
            'variant' => 'thumbnail',
            'mime_type' => 'image/webp',
            'width' => 32,
            'height' => 24,
            'storage_disk' => 'media_private',
            'storage_path' => $derivativePath,
            'checksum_sha256' => hash('sha256', 'derivative-bytes'),
            'status' => 'ready',
            'created_at' => now(),
        ]);

        DB::table('site_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        (new PurgeMediaAsset('site', $tenantId, (int) $owner->id, $assetId, 'purge-test-request'))->handle();

        self::assertDatabaseMissing('site_media_assets', ['id' => $assetId]);
        Storage::disk('media_private')->assertMissing((string) $asset->original_path);
        Storage::disk('media_private')->assertMissing($versionPath);
        Storage::disk('media_private')->assertMissing($derivativePath);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'asset.purged',
        ]);
        $audit = DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->where('action', 'asset.purged')->first();
        self::assertNotNull($audit);
        self::assertStringContainsString((string) $assetId, (string) $audit->metadata);
    }

    public function test_purge_job_keeps_a_site_asset_when_usage_references_exist(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-blocked@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('still-used.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);

        DB::table('site_media_usages')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'content_type' => 'content_page',
            'content_id' => '9001',
            'usage_key' => 'body',
            'alt_override' => 'تصویر در حال استفاده',
            'alt_override_set' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('site_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        (new PurgeMediaAsset('site', $tenantId, (int) $owner->id, $assetId))->handle();

        self::assertDatabaseHas('site_media_assets', ['id' => $assetId]);
        self::assertTrue(Storage::disk('media_private')->exists((string) $asset->original_path));
    }

    public function test_site_media_purge_preserves_assets_referenced_by_watermark_logos(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-site-watermark-reference@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('protected-site-watermark.png', 64, 48)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);

        DB::table('site_media_watermark_presets')->insert([
            'tenant_id' => $tenantId,
            'name' => 'Protected site logo',
            'kind' => 'image',
            'level' => 'light',
            'logo_asset_id' => $assetId,
            'config' => json_encode([], JSON_THROW_ON_ERROR),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('site_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        (new PurgeMediaAsset('site', $tenantId, (int) $owner->id, $assetId, 'site-watermark-reference-purge-test'))->handle();

        self::assertDatabaseHas('site_media_assets', ['tenant_id' => $tenantId, 'id' => $assetId]);
        self::assertDatabaseHas('site_media_watermark_presets', [
            'tenant_id' => $tenantId,
            'logo_asset_id' => $assetId,
        ]);
        Storage::disk('media_private')->assertExists((string) $asset->original_path);
        self::assertDatabaseMissing('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.purged',
        ]);
    }

    public function test_purge_requires_the_dedicated_permission_for_members(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-permission@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('permission-purge.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $this->deleteJson('/api/v1/media/site/assets/'.$assetId)->assertOk();

        $member = User::factory()->create(['name' => 'Purge Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->deleteJson('/api/v1/media/site/assets/'.$assetId.'/purge')
            ->assertForbidden();
    }

    public function test_user_media_restore_is_owner_scoped_atomic_and_audited(): void
    {
        [$owner] = $this->owner('media-user-restore@example.com');
        [$other] = $this->owner('media-user-restore-other@example.com');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('restore-avatar.png', 96, 96)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->deleteJson('/api/v1/media/user/assets/'.$assetId)->assertOk();
        self::assertNotNull(DB::table('user_media_assets')->where('id', $assetId)->value('deleted_at'));

        $this->actingAs($other)
            ->postJson('/api/v1/media/user/assets/'.$assetId.'/restore')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'ASSET_NOT_FOUND');

        $this->actingAs($owner)
            ->postJson('/api/v1/media/user/assets/'.$assetId.'/restore')
            ->assertOk()
            ->assertJsonPath('asset.id', $assetId);

        self::assertNull(DB::table('user_media_assets')->where('id', $assetId)->value('deleted_at'));
        self::assertDatabaseHas('user_media_audit_events', [
            'asset_id' => $assetId,
            'action' => 'asset.deleted',
        ]);
        self::assertDatabaseHas('user_media_audit_events', [
            'asset_id' => $assetId,
            'action' => 'asset.restored',
        ]);
    }

    public function test_user_media_bulk_restore_is_owner_scoped_and_audited(): void
    {
        [$owner] = $this->owner('media-user-bulk-restore@example.com');
        [$other] = $this->owner('media-user-bulk-restore-other@example.com');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('bulk-restore.png', 96, 96)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $this->deleteJson('/api/v1/media/user/assets/'.$assetId)->assertOk();

        $this->actingAs($other)
            ->postJson('/api/v1/media/user/assets/bulk-restore', ['asset_ids' => [$assetId]])
            ->assertStatus(207)
            ->assertJsonPath('results.0.code', 'ASSET_NOT_FOUND');

        $this->actingAs($owner)
            ->postJson('/api/v1/media/user/assets/bulk-restore', ['asset_ids' => [$assetId]])
            ->assertOk()
            ->assertJsonPath('summary.succeeded', 1)
            ->assertJsonPath('results.0.status', 'success');

        self::assertNull(DB::table('user_media_assets')->where('id', $assetId)->value('deleted_at'));
        self::assertDatabaseHas('user_media_audit_events', [
            'asset_id' => $assetId,
            'action' => 'asset.restored',
        ]);
    }

    public function test_user_media_purge_removes_only_owner_scoped_files_after_retention(): void
    {
        [$owner, $tenantId] = $this->owner('media-user-purge@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('user-purge.png', 96, 96)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/user/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('user-purge-revision.png', 96, 96)->mimeType('image/png'),
        ])->assertOk();

        $asset = DB::table('user_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $owner->id)
            ->where('id', $assetId)
            ->first();
        self::assertNotNull($asset);

        $versionPath = 'user-media/'.$tenantId.'/'.$owner->id.'/versions/'.$assetId.'/purge-version.webp';
        Storage::disk('media_private')->put($versionPath, 'user-version-bytes');
        DB::table('user_media_asset_versions')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'asset_id' => $assetId,
            'version_number' => 2,
            'storage_disk' => 'media_private',
            'original_path' => $versionPath,
            'checksum_sha256' => hash('sha256', 'user-version-bytes'),
            'byte_size' => strlen('user-version-bytes'),
            'created_at' => now(),
        ]);
        $versions = DB::table('user_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $owner->id)
            ->where('asset_id', $assetId)
            ->get();
        $derivativePath = 'user-media/'.$tenantId.'/'.$owner->id.'/derivatives/purge-thumbnail.webp';
        Storage::disk('media_private')->put($derivativePath, 'user-derivative-bytes');
        DB::table('user_media_derivatives')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'asset_id' => $assetId,
            'variant' => 'thumbnail',
            'mime_type' => 'image/webp',
            'width' => 32,
            'height' => 32,
            'storage_disk' => 'media_private',
            'storage_path' => $derivativePath,
            'checksum_sha256' => hash('sha256', 'user-derivative-bytes'),
            'status' => 'ready',
            'created_at' => now(),
        ]);
        $derivatives = DB::table('user_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $owner->id)
            ->where('asset_id', $assetId)
            ->get();
        self::assertNotEmpty($versions);
        self::assertNotEmpty($derivatives);

        DB::table('user_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        (new PurgeMediaAsset('user', $tenantId, (int) $owner->id, $assetId, 'user-purge-test'))->handle();

        self::assertDatabaseMissing('user_media_assets', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'id' => $assetId,
        ]);
        Storage::disk((string) $asset->storage_disk)->assertMissing((string) $asset->original_path);
        foreach ($versions as $version) {
            Storage::disk((string) $version->storage_disk)->assertMissing((string) $version->original_path);
        }
        foreach ($derivatives as $derivative) {
            Storage::disk((string) $derivative->storage_disk)->assertMissing((string) $derivative->storage_path);
        }

        $audit = DB::table('user_media_audit_events')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $owner->id)
            ->where('action', 'asset.purged')
            ->latest('id')
            ->first();
        self::assertNotNull($audit);
        $metadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($assetId, $metadata['purged_asset_id']);
    }

    public function test_user_media_purge_job_preserves_an_avatar_referenced_by_the_profile(): void
    {
        [$owner, $tenantId] = $this->owner('media-user-purge-avatar-reference@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('protected-avatar.png', 96, 96)->mimeType('image/png'),
            'avatar' => true,
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $this->patchJson('/api/v1/user', ['name' => 'Media Owner', 'avatar_asset_id' => $assetId])->assertOk();

        $asset = DB::table('user_media_assets')->where('tenant_id', $tenantId)->where('owner_user_id', $owner->id)->where('id', $assetId)->first();
        self::assertNotNull($asset);
        DB::table('user_media_assets')->where('id', $assetId)->update(['deleted_at' => now()->subDays(31)]);

        (new PurgeMediaAsset('user', $tenantId, (int) $owner->id, $assetId, 'avatar-reference-purge-test'))->handle();

        self::assertDatabaseHas('user_media_assets', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'id' => $assetId,
        ]);
        self::assertSame($assetId, (int) DB::table('users')->where('id', $owner->id)->value('avatar_asset_id'));
        Storage::disk('media_private')->assertExists((string) $asset->original_path);
        self::assertDatabaseMissing('user_media_audit_events', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'asset_id' => $assetId,
            'action' => 'asset.purged',
        ]);
    }

    public function test_user_media_purge_preserves_assets_referenced_by_watermark_logos(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-user-watermark-reference@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('protected-user-watermark.png', 64, 48)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('user_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $owner->id)
            ->where('id', $assetId)
            ->first();
        self::assertNotNull($asset);

        DB::table('user_media_watermark_presets')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'name' => 'Protected user logo',
            'kind' => 'image',
            'level' => 'light',
            'logo_asset_id' => $assetId,
            'config' => json_encode([], JSON_THROW_ON_ERROR),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        (new PurgeMediaAsset('user', $tenantId, (int) $owner->id, $assetId, 'user-watermark-reference-purge-test'))->handle();

        self::assertDatabaseHas('user_media_assets', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'id' => $assetId,
        ]);
        self::assertDatabaseHas('user_media_watermark_presets', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'logo_asset_id' => $assetId,
        ]);
        Storage::disk('media_private')->assertExists((string) $asset->original_path);
        self::assertDatabaseMissing('user_media_audit_events', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'asset_id' => $assetId,
            'action' => 'asset.purged',
        ]);
    }

    public function test_purge_job_retries_idempotently_after_a_partial_physical_delete(): void
    {
        [$owner, $tenantId] = $this->owner('media-purge-partial-failure@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('partial-purge.jpg', 64, 48)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);

        $versionPath = 'site-media/'.$tenantId.'/versions/partial-purge-version.webp';
        $derivativePath = 'site-media/'.$tenantId.'/derivatives/partial-purge-thumbnail.webp';
        Storage::disk('media_private')->put($versionPath, 'version-bytes');
        Storage::disk('media_private')->put($derivativePath, 'derivative-bytes');

        $versionId = DB::table('site_media_asset_versions')->insertGetId([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_number' => 2,
            'storage_disk' => 'media_private',
            'original_path' => $versionPath,
            'checksum_sha256' => hash('sha256', 'version-bytes'),
            'byte_size' => strlen('version-bytes'),
            'created_by_user_id' => $owner->id,
            'created_at' => now(),
        ]);
        DB::table('site_media_derivatives')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_id' => $versionId,
            'variant' => 'thumbnail',
            'mime_type' => 'image/webp',
            'width' => 32,
            'height' => 24,
            'storage_disk' => 'media_private',
            'storage_path' => $derivativePath,
            'checksum_sha256' => hash('sha256', 'derivative-bytes'),
            'status' => 'ready',
            'created_at' => now(),
        ]);
        DB::table('site_media_assets')->where('id', $assetId)->update([
            'deleted_at' => now()->subDays(31),
        ]);

        $realDisk = Storage::disk('media_private');
        $disk = Mockery::mock($realDisk)->makePartial();
        $deleteCalls = 0;
        $disk->shouldReceive('delete')->times(2)->andReturnUsing(
            static function (mixed $path) use ($realDisk, &$deleteCalls): bool {
                $deleteCalls++;
                if ($deleteCalls === 2) {
                    throw new RuntimeException('Simulated storage interruption.');
                }

                return $realDisk->delete($path);
            },
        );
        Storage::getFacadeRoot()->set('media_private', $disk);

        $job = new PurgeMediaAsset('site', $tenantId, (int) $owner->id, $assetId, 'partial-purge-request');
        try {
            $job->handle();
            self::fail('The first purge attempt must propagate the storage failure for queue retry.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated storage interruption.', $exception->getMessage());
        }

        self::assertDatabaseHas('site_media_assets', ['id' => $assetId]);
        self::assertDatabaseHas('site_media_asset_versions', ['asset_id' => $assetId, 'id' => $versionId]);
        self::assertDatabaseHas('site_media_derivatives', ['asset_id' => $assetId]);
        self::assertDatabaseMissing('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'asset.purged',
        ]);

        Storage::getFacadeRoot()->set('media_private', $realDisk);
        $job->handle();

        self::assertDatabaseMissing('site_media_assets', ['id' => $assetId]);
        $purgedEvents = DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->where('action', 'asset.purged');
        self::assertSame(1, $purgedEvents->count());
        $audit = $purgedEvents->first();
        self::assertNotNull($audit);
        $metadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($assetId, $metadata['purged_asset_id']);
        self::assertSame(3, $metadata['deleted_file_count']);
    }

    public function test_user_version_history_calculates_version_number_inside_owner_scope(): void
    {
        [$owner, $tenantId] = $this->owner('media-version-history-owner-scope@example.com');
        [$other] = $this->owner('media-version-history-other-scope@example.com');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('owner-scope.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        DB::table('user_media_asset_versions')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $other->id,
            'asset_id' => $assetId,
            'version_number' => 99,
            'storage_disk' => 'media_private',
            'original_path' => 'user-media/foreign/version-99.webp',
            'checksum_sha256' => hash('sha256', 'foreign'),
            'byte_size' => 7,
            'created_at' => now(),
        ]);

        $history = $this->actingAs($owner)
            ->getJson('/api/v1/media/user/assets/'.$assetId.'/versions')
            ->assertOk();

        self::assertSame(1, $history->json('current_version.version_number'));
        self::assertCount(0, $history->json('versions'));
        self::assertSame(99, (int) DB::table('user_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->where('owner_user_id', (int) $other->id)
            ->value('version_number'));
    }
}
