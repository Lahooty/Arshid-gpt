<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Storage;
use Modules\\Asset\\Application\\Services\\CleanupMigratedMediaStorageSources;
use Tests\\TestCase;

final class MediaStorageSourceCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('legacy');
        Storage::fake('media_private');
    }

    public function test_dry_run_verifies_destination_and_never_deletes_source(): void
    {
        $this->seedMigratedSiteAsset();

        $result = app(CleanupMigratedMediaStorageSources::class)->cleanup('site', false);

        $this->assertSame(1, $result['eligible']);
        $this->assertSame(0, $result['deleted']);
        $this->assertTrue(Storage::disk('legacy')->exists('old/photo.webp'));
        $this->assertSame(1, DB::table('site_media_audit_events')->where('action', 'asset.storage_path_migrated')->count());
    }

    public function test_apply_deletes_only_after_both_files_match_audit_checksum_and_records_cleanup(): void
    {
        $this->seedMigratedSiteAsset();

        $result = app(CleanupMigratedMediaStorageSources::class)->cleanup('site', true);

        $this->assertSame(1, $result['deleted']);
        $this->assertFalse(Storage::disk('legacy')->exists('old/photo.webp'));
        $this->assertTrue(Storage::disk('media_private')->exists('site-media/tenant-a/images/2026/10/1-photo.webp'));
        $this->assertSame(1, DB::table('site_media_audit_events')->where('action', 'asset.storage_source_cleaned')->count());
    }

    public function test_source_is_retained_when_destination_is_missing_or_checksum_is_wrong(): void
    {
        $this->seedMigratedSiteAsset();
        Storage::disk('media_private')->put('site-media/tenant-a/images/2026/10/1-photo.webp', 'corrupt');

        $result = app(CleanupMigratedMediaStorageSources::class)->cleanup('site', true);

        $this->assertSame(1, $result['failed']);
        $this->assertTrue(Storage::disk('legacy')->exists('old/photo.webp'));
    }

    public function test_source_is_retained_while_any_media_record_still_references_it(): void
    {
        $this->seedMigratedSiteAsset();
        DB::table('site_media_asset_versions')->insert([
            'tenant_id' => 'tenant-a',
            'asset_id' => 1,
            'version_number' => 2,
            'storage_disk' => 'legacy',
            'original_path' => 'old/photo.webp',
            'checksum_sha256' => hash('sha256', 'photo-bytes'),
            'byte_size' => 11,
            'created_at' => now(),
        ]);

        $result = app(CleanupMigratedMediaStorageSources::class)->cleanup('site', true);

        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['deleted']);
        $this->assertTrue(Storage::disk('legacy')->exists('old/photo.webp'));
    }

    private function seedMigratedSiteAsset(): void
    {
        $bytes = 'photo-bytes';
        Storage::disk('legacy')->put('old/photo.webp', $bytes);
        Storage::disk('media_private')->put('site-media/tenant-a/images/2026/10/1-photo.webp', $bytes);

        DB::table('site_media_assets')->insert([
            'id' => 1,
            'tenant_id' => 'tenant-a',
            'original_name' => 'photo.webp',
            'mime_type' => 'image/webp',
            'extension' => 'webp',
            'byte_size' => strlen($bytes),
            'checksum_sha256' => hash('sha256', $bytes),
            'storage_disk' => 'media_private',
            'original_path' => 'site-media/tenant-a/images/2026/10/1-photo.webp',
            'processing_status' => 'ready',
            'metadata' => '{}',
            'created_at' => '2026-10-11 09:00:00',
            'updated_at' => '2026-10-11 09:00:00',
        ]);

        DB::table('site_media_audit_events')->insert([
            'tenant_id' => 'tenant-a',
            'asset_id' => 1,
            'action' => 'asset.storage_path_migrated',
            'metadata' => json_encode([
                'record_table' => 'site_media_assets',
                'record_id' => 1,
                'old_disk' => 'legacy',
                'old_path' => 'old/photo.webp',
                'new_disk' => 'media_private',
                'new_path' => 'site-media/tenant-a/images/2026/10/1-photo.webp',
                'sha256' => hash('sha256', $bytes),
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
