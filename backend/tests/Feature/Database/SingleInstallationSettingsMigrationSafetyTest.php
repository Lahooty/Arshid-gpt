<?php

declare(strict_types=1);

namespace Tests\\Feature\\Database;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use Tests\\TestCase;

final class SingleInstallationSettingsMigrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_conversion_aborts_without_deleting_rows_when_multiple_legacy_records_exist(): void
    {
        Schema::dropIfExists('site_settings');

        Schema::create('tenant_settings', function ($table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->string('timezone')->default('UTC');
            $table->timestamps();
        });

        DB::table('tenant_settings')->insert([
            ['tenant_id' => 'legacy-site-a', 'timezone' => 'Europe/Dublin', 'created_at' => now(), 'updated_at' => now()],
            ['tenant_id' => 'legacy-site-b', 'timezone' => 'Asia/Tehran', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $migration = require database_path('migrations/2026_12_11_000002_convert_site_settings_to_single_installation.php');

        try {
            $migration->up();
            self::fail('Migration must stop when multiple legacy settings rows exist.');
        } catch (\\RuntimeException $exception) {
            self::assertStringContainsString('No records were deleted', $exception->getMessage());
        }

        self::assertSame(2, DB::table('tenant_settings')->count());
        self::assertSame(2, DB::table('tenant_settings')->distinct()->count('tenant_id'));
    }
}
