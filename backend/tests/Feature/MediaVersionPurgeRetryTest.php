<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PurgeMediaAssetVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class MediaVersionPurgeRetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_purge_retry_finishes_database_cleanup_when_version_file_was_already_deleted(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Media Purge Owner',
            'media-version-purge-retry@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('revision.txt', 'revision one'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('revision.txt', 'revision two'),
        ])->assertOk();
        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->createWithContent('revision.txt', 'revision three'),
        ])->assertOk();

        $versions = DB::table('site_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->orderBy('version_number')
            ->get();
        self::assertGreaterThanOrEqual(2, $versions->count());

        $deletedVersion = $versions->first();
        $remainingVersion = $versions->last();
        self::assertNotNull($deletedVersion);
        self::assertNotNull($remainingVersion);

        Storage::disk((string) $deletedVersion->storage_disk)->delete((string) $deletedVersion->original_path);
        DB::table('site_media_asset_versions')->where('id', $deletedVersion->id)->update([
            'deleted_at' => now()->subDays(31),
            'purge_after' => now()->subDay(),
        ]);

        (new PurgeMediaAssetVersion(
            'site',
            $tenantId,
            (int) $owner->id,
            $assetId,
            (int) $deletedVersion->id,
            'version-purge-retry-test',
        ))->handle();

        self::assertDatabaseMissing('site_media_asset_versions', ['id' => $deletedVersion->id]);
        self::assertDatabaseHas('site_media_asset_versions', [
            'id' => $remainingVersion->id,
            'deleted_at' => null,
        ]);

        $audit = DB::table('site_media_audit_events')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->where('action', 'asset.version_deleted')
            ->latest('id')
            ->first();
        self::assertNotNull($audit);
        $metadata = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        self::assertTrue($metadata['file_already_missing'] ?? false);
    }
}
