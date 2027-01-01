<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SingleInstallationMediaMigrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_media_conversion_aborts_without_rewriting_duplicate_upload_keys(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (['site_media_audit_events', 'site_media_watermark_presets', 'site_media_usages', 'site_media_derivatives', 'site_media_asset_versions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::dropIfExists('site_media_assets');
        Schema::create('site_media_assets', function ($table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('upload_key')->nullable();
            $table->timestamps();
        });

        Schema::enableForeignKeyConstraints();

        DB::table('site_media_assets')->insert([
            ['tenant_id' => 'legacy-site-a', 'upload_key' => 'same-upload-key', 'created_at' => now(), 'updated_at' => now()],
            ['tenant_id' => 'legacy-site-b', 'upload_key' => 'same-upload-key', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $migration = require database_path('migrations/2026_12_11_000007_remove_media_tenant_columns.php');
        $method = new \ReflectionMethod($migration, 'consolidateSingleInstallationRows');
        $method->setAccessible(true);

        try {
            $method->invoke($migration);
            self::fail('Media conversion must stop when upload keys collide.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            self::assertStringContainsString('duplicate key values', $exception->getMessage());
        }

        self::assertSame(2, DB::table('site_media_assets')->count());
        self::assertSame(2, DB::table('site_media_assets')->where('upload_key', 'same-upload-key')->count());
        self::assertSame(2, DB::table('site_media_assets')->distinct()->count('tenant_id'));
    }
}
