<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Application\Services\MigrateMediaStoragePaths;
use Tests\TestCase;

final class MediaStoragePathMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('legacy');
        Storage::fake('media_private');

        foreach (['site', 'user'] as $library) {
            $prefix = $library.'_media';
            Schema::create($prefix.'_assets', function (Blueprint $table) use ($library): void {
                $table->id();
                $table->string('tenant_id');
                if ($library === 'user') {
                    $table->unsignedBigInteger('owner_user_id');
                }
                $table->string('storage_disk');
                $table->string('original_path');
                $table->string('mime_type');
                $table->string('checksum_sha256')->nullable();
                $table->timestamp('created_at')->nullable();
            });
            Schema::create($prefix.'_asset_versions', function (Blueprint $table) use ($library): void {
                $table->id();
                $table->string('tenant_id');
                if ($library === 'user') {
                    $table->unsignedBigInteger('owner_user_id');
                }
                $table->unsignedBigInteger('asset_id');
                $table->string('storage_disk');
                $table->string('original_path');
                $table->string('checksum_sha256')->nullable();
                $table->timestamp('created_at')->nullable();
            });
            Schema::create($prefix.'_derivatives', function (Blueprint $table) use ($library): void {
                $table->id();
                $table->string('tenant_id');
                if ($library === 'user') {
                    $table->unsignedBigInteger('owner_user_id');
                }
                $table->unsignedBigInteger('asset_id');
                $table->string('storage_disk');
                $table->string('storage_path');
                $table->string('checksum_sha256')->nullable();
                $table->timestamp('created_at')->nullable();
            });
            Schema::create($prefix.'_audit_events', function (Blueprint $table) use ($library): void {
                $table->id();
                $table->string('tenant_id');
                $table->unsignedBigInteger('actor_user_id')->nullable();
                if ($library === 'user') {
                    $table->unsignedBigInteger('owner_user_id')->nullable();
                }
                $table->unsignedBigInteger('asset_id')->nullable();
                $table->string('action');
                $table->string('request_id')->nullable();
                $table->text('metadata');
                $table->timestamp('created_at');
            });
        }
    }

    protected function tearDown(): void
    {
        foreach (['site', 'user'] as $library) {
            $prefix = $library.'_media';
            foreach (['_audit_events', '_derivatives', '_asset_versions', '_assets'] as $suffix) {
                Schema::dropIfExists($prefix.$suffix);
            }
        }

        parent::tearDown();
    }

    public function test_site_media_original_versions_and_derivatives_are_migrated_and_audited(): void
    {
        $asset = $this->seedAsset('site', 'site-old/image.webp');
        Storage::disk('legacy')->put('site-old/image.webp', 'original-image');
        Storage::disk('legacy')->put('site-old/version.webp', 'historical-image');
        Storage::disk('legacy')->put('site-old/thumb.webp', 'thumbnail');

        DB::table('site_media_asset_versions')->insert([
            'tenant_id' => 'tenant-a', 'asset_id' => $asset->id, 'storage_disk' => 'legacy',
            'original_path' => 'site-old/version.webp', 'checksum_sha256' => hash('sha256', 'historical-image'),
            'created_at' => '2026-10-12 10:00:00',
        ]);
        DB::table('site_media_derivatives')->insert([
            'tenant_id' => 'tenant-a', 'asset_id' => $asset->id, 'storage_disk' => 'legacy',
            'storage_path' => 'site-old/thumb.webp', 'checksum_sha256' => hash('sha256', 'thumbnail'),
            'created_at' => '2026-10-13 10:00:00',
        ]);

        $result = app(MigrateMediaStoragePaths::class)->migrateAsset('site', $asset, true);

        $this->assertSame(['migrated' => 3, 'skipped' => 0, 'failed' => 0], [
            'migrated' => $result['migrated'], 'skipped' => $result['skipped'], 'failed' => $result['failed'],
        ]);
        $this->assertSame(3, DB::table('site_media_audit_events')->count());
        $this->assertSame('media_private', DB::table('site_media_assets')->value('storage_disk'));
        $this->assertSame('legacy', DB::table('site_media_assets')->value('storage_disk') === 'legacy' ? 'legacy' : 'media_private');
        $this->assertTrue(Storage::disk('legacy')->exists('site-old/image.webp'));
        $this->assertTrue(Storage::disk('media_private')->allFiles('site-media/tenant-a/images/2026/10') !== []);
    }

    public function test_user_media_uses_owner_scoped_avatar_path_and_preserves_source(): void
    {
        $asset = $this->seedAsset('user', 'legacy/avatars/profile.webp', 42);
        Storage::disk('legacy')->put('legacy/avatars/profile.webp', 'avatar-bytes');

        $result = app(MigrateMediaStoragePaths::class)->migrateAsset('user', $asset, true);

        $this->assertSame(1, $result['migrated']);
        $row = DB::table('user_media_assets')->first();
        $this->assertSame('media_private', $row->storage_disk);
        $this->assertStringStartsWith('user-media/tenant-a/42/avatars/2026/10/', $row->original_path);
        $this->assertTrue(Storage::disk('legacy')->exists('legacy/avatars/profile.webp'));
        $this->assertSame(42, DB::table('user_media_audit_events')->value('owner_user_id'));
    }

    public function test_dry_run_does_not_copy_or_update_database(): void
    {
        $asset = $this->seedAsset('site', 'old/dry.webp');
        Storage::disk('legacy')->put('old/dry.webp', 'dry-run');

        $result = app(MigrateMediaStoragePaths::class)->migrateAsset('site', $asset, false);

        $this->assertSame(1, $result['migrated']);
        $this->assertSame('legacy', DB::table('site_media_assets')->value('storage_disk'));
        $this->assertSame(0, DB::table('site_media_audit_events')->count());
        $this->assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_missing_source_and_checksum_mismatch_fail_without_changing_database(): void
    {
        $missing = $this->seedAsset('site', 'old/missing.webp');
        $missingResult = app(MigrateMediaStoragePaths::class)->migrateAsset('site', $missing, true);
        $this->assertSame(1, $missingResult['failed']);

        $bad = $this->seedAsset('site', 'old/bad.webp', null, hash('sha256', 'expected'));
        Storage::disk('legacy')->put('old/bad.webp', 'different');
        $badResult = app(MigrateMediaStoragePaths::class)->migrateAsset('site', $bad, true);

        $this->assertSame(1, $badResult['failed']);
        $this->assertSame('legacy', DB::table('site_media_assets')->where('id', $bad->id)->value('storage_disk'));
        $this->assertSame(0, DB::table('site_media_audit_events')->count());
        $this->assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_rerunning_migration_skips_canonical_file_without_renaming_it_again(): void
    {
        $asset = $this->seedAsset('site', 'legacy/retry.webp');
        Storage::disk('legacy')->put('legacy/retry.webp', 'repeat-safe');

        $migrator = app(MigrateMediaStoragePaths::class);
        $first = $migrator->migrateAsset('site', $asset, true);
        $this->assertSame(1, $first['migrated']);
        $second = $migrator->migrateAsset('site', DB::table('site_media_assets')->where('id', $asset->id)->first(), true);

        $this->assertSame(1, $second['skipped']);
        $this->assertSame(0, $second['failed']);
        $this->assertSame(1, DB::table('site_media_audit_events')->count());
    }

    private function seedAsset(string $library, string $path, ?int $ownerId = null, ?string $checksum = null): object
    {
        $prefix = $library.'_media';
        $values = [
            'tenant_id' => 'tenant-a',
            'storage_disk' => 'legacy',
            'original_path' => $path,
            'mime_type' => 'image/webp',
            'checksum_sha256' => $checksum ?? hash('sha256', $library === 'user' ? 'avatar-bytes' : 'original-image'),
            'created_at' => '2026-10-11 09:00:00',
        ];
        if ($library === 'user') {
            $values['owner_user_id'] = $ownerId ?? 42;
        }
        $id = DB::table($prefix.'_assets')->insertGetId($values);

        return DB::table($prefix.'_assets')->where('id', $id)->first();
    }
}
