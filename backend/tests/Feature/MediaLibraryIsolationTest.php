<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class MediaLibraryIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_site_assets_and_folders_cannot_cross_tenant_boundaries(): void
    {
        [$firstOwner] = $this->owner('media-isolation-first@example.com');
        [$secondOwner] = $this->owner('media-isolation-second@example.com');

        $folder = $this->actingAs($firstOwner)->postJson('/api/v1/media/site/folders', [
            'name' => 'Private folder',
        ])->assertCreated();
        $folderId = (int) $folder->json('folder.id');

        $upload = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('private.txt', 'first tenant only'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->actingAs($secondOwner)
            ->getJson('/api/v1/media/site/assets')
            ->assertOk()
            ->assertJsonCount(0, 'assets.data');

        $this->get('/api/v1/media/site/assets/'.$assetId.'/download')->assertNotFound();

        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('foreign-folder.txt', 'must not be stored'),
            'folder_id' => $folderId,
        ])->assertNotFound()->assertJsonPath('error.code', 'FOLDER_NOT_FOUND');
    }

    public function test_site_and_user_libraries_return_only_their_own_assets(): void
    {
        [$owner] = $this->owner('media-library-separation@example.com');

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site-only.txt', 'site asset'),
        ])->assertCreated();

        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('user-only.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();

        $siteAssets = $this->getJson('/api/v1/media/site/assets')
            ->assertOk()
            ->assertJsonCount(1, 'assets.data');
        $userAssets = $this->getJson('/api/v1/media/user/assets')
            ->assertOk()
            ->assertJsonCount(1, 'assets.data');

        self::assertSame('site-only.txt', $siteAssets->json('assets.data.0.name'));
        self::assertSame('user-only.png', $userAssets->json('assets.data.0.name'));
    }

    public function test_asset_and_folder_ids_cannot_be_used_across_library_boundaries(): void
    {
        [$owner] = $this->owner('media-cross-library-ids@example.com');

        $siteFolder = $this->actingAs($owner)->postJson('/api/v1/media/site/folders', [
            'name' => 'Site only folder',
        ])->assertCreated();
        $siteFolderId = (int) $siteFolder->json('folder.id');

        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site-first.txt', 'site one'),
        ])->assertCreated();
        $siteSecond = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site-second.txt', 'site two'),
        ])->assertCreated();
        $siteSecondId = (int) $siteSecond->json('asset.id');

        $userUpload = $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('user-only.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();

        $this->get('/api/v1/media/user/assets/'.$siteSecondId.'/download')->assertNotFound();

        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('wrong-folder.png', 64, 64)->mimeType('image/png'),
            'folder_id' => $siteFolderId,
        ])->assertStatus(422)->assertJsonPath('error.code', 'USER_MEDIA_FOLDERS_DISABLED');

        self::assertDatabaseMissing('user_media_folders', ['id' => $siteFolderId]);
    }

    public function test_site_media_copy_to_user_library_preserves_file_integrity_and_strips_site_alt(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-copy@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('transfer-source.txt', 'transfer source bytes'),
        ])->assertCreated();
        $siteAssetId = (int) $upload->json('asset.id');

        DB::table('site_media_assets')->where('id', $siteAssetId)->update([
            'metadata' => json_encode(['alt' => 'متن جایگزین سایت', 'custom' => 'preserved'], JSON_THROW_ON_ERROR),
        ]);
        $source = DB::table('site_media_assets')->where('id', $siteAssetId)->first();
        self::assertNotNull($source);
        self::assertSame($tenantId, (string) $source->tenant_id, 'Uploaded Site Media must belong to the authenticated account tenant.');
        $sourceBytes = Storage::disk('media_private')->get((string) $source->original_path);

        $transfer = $this->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'copy',
        ]);
        self::assertSame(200, $transfer->status(), json_encode($transfer->json(), JSON_THROW_ON_ERROR));
        $transfer->assertJsonPath('operation', 'copy')
            ->assertJsonPath('usage_count', 0);

        $userAssetId = (int) $transfer->json('asset.id');
        $destination = DB::table('user_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('id', $userAssetId)
            ->first();

        self::assertNotNull($destination);
        self::assertSame((int) $owner->id, (int) $destination->owner_user_id);
        self::assertStringStartsWith('user-media/'.$tenantId.'/'.(int) $owner->id.'/', (string) $destination->original_path);
        self::assertSame($sourceBytes, Storage::disk('media_private')->get((string) $destination->original_path));
        self::assertSame(hash('sha256', $sourceBytes), $destination->checksum_sha256);

        $metadata = json_decode((string) $destination->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('alt', $metadata);
        self::assertSame('preserved', $metadata['custom']);
        self::assertSame('noindex, nofollow, noarchive', $metadata['robots']);
        self::assertDatabaseHas('site_media_assets', ['id' => $siteAssetId, 'deleted_at' => null]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $siteAssetId,
            'action' => 'asset.transferred_to_user_media',
        ]);
        self::assertDatabaseHas('user_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $userAssetId,
            'owner_user_id' => (int) $owner->id,
            'action' => 'asset.received_from_site_media',
        ]);
    }

    public function test_unused_site_media_can_be_moved_to_user_library(): void
    {
        [$owner, $tenantId] = $this->owner('media-site-to-user-move@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site-move-source.txt', 'move site bytes'),
        ])->assertCreated();
        $siteAssetId = (int) $upload->json('asset.id');
        $sourcePath = (string) DB::table('site_media_assets')->where('id', $siteAssetId)->value('original_path');

        $toUser = $this->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'move',
        ])->assertOk()->assertJsonPath('operation', 'move')->assertJsonPath('usage_count', 0);

        self::assertDatabaseMissing('site_media_assets', ['id' => $siteAssetId]);
        self::assertFalse(Storage::disk('media_private')->exists($sourcePath));
        self::assertDatabaseHas('user_media_assets', [
            'tenant_id' => $tenantId,
            'original_name' => 'site-move-source.txt',
            'deleted_at' => null,
        ]);

        $userAssetId = (int) $toUser->json('asset.id');
        $userMetadata = json_decode(
            (string) DB::table('user_media_assets')->where('id', $userAssetId)->value('metadata'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $userMetadata['transferred_from']['original_owner_user_id'] = (int) $owner->id + 100000;
        DB::table('user_media_assets')->where('id', $userAssetId)->update([
            'metadata' => json_encode($userMetadata, JSON_THROW_ON_ERROR),
        ]);

        $backToSite = $this->postJson('/api/v1/media/user/assets/'.$userAssetId.'/transfer-to-site', [
            'operation' => 'copy',
        ])->assertOk();
        $backToSiteAssetId = (int) $backToSite->json('asset.id');
        $backMetadata = json_decode(
            (string) DB::table('site_media_assets')->where('id', $backToSiteAssetId)->value('metadata'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame((int) $owner->id, $backMetadata['transferred_from']['original_owner_user_id'] ?? null);
        self::assertSame((int) $owner->id, (int) DB::table('media_asset_transfer_lineages')
            ->where('tenant_id', $tenantId)
            ->where('destination_library', 'site')
            ->where('destination_asset_id', $backToSiteAssetId)
            ->value('original_owner_user_id'));
        self::assertDatabaseHas('user_media_assets', ['id' => $userAssetId, 'deleted_at' => null]);
    }

    public function test_site_media_move_is_rejected_while_active_usage_exists(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-used@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('used-site-file.txt', 'still in use'),
        ])->assertCreated();
        $siteAssetId = (int) $upload->json('asset.id');

        DB::table('site_media_usages')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $siteAssetId,
            'content_type' => 'content_page',
            'content_id' => '9100',
            'usage_key' => 'body',
            'alt_override' => null,
            'alt_override_set' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/media/site/assets/'.$siteAssetId.'/transfer-to-user', [
            'operation' => 'move',
        ])->assertStatus(409)->assertJsonPath('error.code', 'MEDIA_TRANSFER_NOT_ALLOWED');

        self::assertDatabaseHas('site_media_assets', ['id' => $siteAssetId, 'deleted_at' => null]);
        self::assertDatabaseMissing('user_media_assets', [
            'tenant_id' => $tenantId,
            'original_name' => 'used-site-file.txt',
        ]);
    }

    public function test_transfer_rejects_corrupt_derivative_and_removes_partial_destination_files(): void
    {
        [$owner, $tenantId] = $this->owner('media-transfer-corrupt-derivative@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('corrupt-derivative.txt', 'source bytes'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        Storage::disk('media_private')->put('site-media/test/corrupt.webp', 'tampered derivative');
        DB::table('site_media_derivatives')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_id' => null,
            'variant' => 'thumbnail',
            'mime_type' => 'image/webp',
            'width' => 10,
            'height' => 10,
            'storage_disk' => 'media_private',
            'storage_path' => 'site-media/test/corrupt.webp',
            'checksum_sha256' => hash('sha256', 'expected derivative'),
            'watermark_preset_key' => null,
            'status' => 'ready',
            'created_at' => now(),
        ]);

        $before = Storage::disk('media_private')->allFiles();
        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/transfer-to-user', [
            'operation' => 'copy',
        ])->assertServerError();

        self::assertDatabaseMissing('user_media_assets', [
            'tenant_id' => $tenantId,
            'original_name' => 'corrupt-derivative.txt',
        ]);
        self::assertSame($before, Storage::disk('media_private')->allFiles());
        self::assertDatabaseHas('site_media_assets', ['id' => $assetId, 'deleted_at' => null]);
    }

    public function test_user_media_copy_to_site_library_preserves_file_integrity_and_audits_both_libraries(): void
    {
        [$owner, $tenantId] = $this->owner('media-user-to-site-copy@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('user-transfer-source.txt', 'user transfer bytes'),
        ])->assertCreated();
        $userAssetId = (int) $upload->json('asset.id');
        $source = DB::table('user_media_assets')->where('id', $userAssetId)->first();
        self::assertNotNull($source);
        $sourceBytes = Storage::disk('media_private')->get((string) $source->original_path);
        DB::table('user_media_assets')->where('id', $userAssetId)->update([
            'metadata' => json_encode(['alt' => 'User alt text', 'custom' => 'keep'], JSON_THROW_ON_ERROR),
        ]);
        $versionBytes = 'historical user media bytes';
        $versionPath = 'user-media/'.$tenantId.'/versions/user-to-site-v2.webp';
        Storage::disk('media_private')->put($versionPath, $versionBytes);
        DB::table('user_media_asset_versions')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $owner->id,
            'asset_id' => $userAssetId,
            'version_number' => 2,
            'storage_disk' => 'media_private',
            'original_path' => $versionPath,
            'checksum_sha256' => hash('sha256', $versionBytes),
            'byte_size' => strlen($versionBytes),
            'created_at' => now(),
        ]);
        $derivativeBytes = 'user derivative bytes';
        $derivativePath = 'user-media/'.$tenantId.'/derivatives/user-to-site-thumbnail.webp';
        Storage::disk('media_private')->put($derivativePath, $derivativeBytes);
        DB::table('user_media_derivatives')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => (int) $owner->id,
            'asset_id' => $userAssetId,
            'version_id' => null,
            'variant' => 'thumbnail',
            'mime_type' => 'image/webp',
            'width' => 32,
            'height' => 24,
            'storage_disk' => 'media_private',
            'storage_path' => $derivativePath,
            'checksum_sha256' => hash('sha256', $derivativeBytes),
            'watermark_preset_key' => null,
            'status' => 'ready',
            'created_at' => now(),
        ]);

        $transfer = $this->postJson('/api/v1/media/user/assets/'.$userAssetId.'/transfer-to-site', [
            'operation' => 'copy',
        ])->assertOk()->assertJsonPath('operation', 'copy')->assertJsonPath('usage_count', 0);

        $siteAssetId = (int) $transfer->json('asset.id');
        $destination = DB::table('site_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('id', $siteAssetId)
            ->first();

        self::assertNotNull($destination);
        self::assertSame((int) $owner->id, (int) $destination->uploaded_by_user_id);
        self::assertStringStartsWith('site-media/'.$tenantId.'/', (string) $destination->original_path);
        self::assertSame($sourceBytes, Storage::disk('media_private')->get((string) $destination->original_path));
        self::assertSame(hash('sha256', $sourceBytes), $destination->checksum_sha256);
        $destinationMetadata = json_decode((string) $destination->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('User alt text', $destinationMetadata['alt']);
        self::assertSame('keep', $destinationMetadata['custom']);
        $copiedVersion = DB::table('site_media_asset_versions')->where('asset_id', $siteAssetId)->where('version_number', 2)->first();
        self::assertNotNull($copiedVersion);
        self::assertSame($versionBytes, Storage::disk('media_private')->get((string) $copiedVersion->original_path));
        $copiedDerivative = DB::table('site_media_derivatives')->where('asset_id', $siteAssetId)->where('variant', 'thumbnail')->first();
        self::assertNotNull($copiedDerivative);
        self::assertSame($derivativeBytes, Storage::disk('media_private')->get((string) $copiedDerivative->storage_path));
        self::assertDatabaseHas('user_media_assets', ['id' => $userAssetId, 'deleted_at' => null]);
        self::assertDatabaseHas('user_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $userAssetId,
            'owner_user_id' => (int) $owner->id,
            'action' => 'asset.transferred_to_site_media',
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $siteAssetId,
            'action' => 'asset.received_from_user_media',
        ]);
    }

    public function test_unused_user_media_can_be_moved_to_site_library(): void
    {
        [$owner, $tenantId] = $this->owner('media-user-to-site-move@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('user-move-source.txt', 'move these bytes'),
        ])->assertCreated();
        $userAssetId = (int) $upload->json('asset.id');
        $sourcePath = (string) DB::table('user_media_assets')->where('id', $userAssetId)->value('original_path');

        $this->postJson('/api/v1/media/user/assets/'.$userAssetId.'/transfer-to-site', [
            'operation' => 'move',
        ])->assertOk()->assertJsonPath('operation', 'move')->assertJsonPath('usage_count', 0);

        self::assertDatabaseMissing('user_media_assets', ['id' => $userAssetId]);
        self::assertFalse(Storage::disk('media_private')->exists($sourcePath));
        self::assertDatabaseHas('site_media_assets', [
            'tenant_id' => $tenantId,
            'original_name' => 'user-move-source.txt',
            'deleted_at' => null,
        ]);
    }

    public function test_user_media_move_is_rejected_while_referenced_by_profile_avatar(): void
    {
        [$owner, $tenantId] = $this->owner('media-user-to-site-used@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('referenced-user-file.txt', 'keep this file'),
        ])->assertCreated();
        $userAssetId = (int) $upload->json('asset.id');

        DB::table('users')->where('id', $owner->id)->update(['avatar_asset_id' => $userAssetId]);

        $this->postJson('/api/v1/media/user/assets/'.$userAssetId.'/transfer-to-site', [
            'operation' => 'move',
        ])->assertStatus(409)->assertJsonPath('error.code', 'MEDIA_TRANSFER_NOT_ALLOWED');

        self::assertDatabaseHas('user_media_assets', ['id' => $userAssetId, 'deleted_at' => null]);
        self::assertDatabaseMissing('site_media_assets', [
            'tenant_id' => $tenantId,
            'original_name' => 'referenced-user-file.txt',
        ]);
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Isolation Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
