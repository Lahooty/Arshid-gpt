<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class MediaSingleInstallSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_media_records_are_single_installation_scoped_without_tenant_columns(): void
    {
        $tables = [
            'site_media_folders', 'site_media_assets', 'site_media_asset_versions',
            'site_media_derivatives', 'site_media_usages', 'site_media_watermark_presets',
            'site_media_audit_events', 'user_media_folders', 'user_media_assets',
            'user_media_asset_versions', 'user_media_derivatives', 'user_media_watermark_presets',
            'user_media_audit_events', 'media_asset_transfer_lineages', 'media_asset_purge_operations',
            'media_upload_idempotencies', 'site_media_library_settings', 'user_media_library_settings',
            'site_media_processing_settings', 'user_media_processing_settings',
            'site_media_processing_setting_events', 'user_media_processing_setting_events', 'media_malware_scan_records',
        ];

        foreach ($tables as $table) {
            self::assertTrue(Schema::hasTable($table), "Expected media table [{$table}] to exist.");
            self::assertFalse(Schema::hasColumn($table, 'tenant_id'), "Media table [{$table}] must not retain tenant_id.");
        }
    }

    public function test_site_and_personal_media_keep_distinct_ownership_contracts(): void
    {
        self::assertTrue(Schema::hasColumn('site_media_assets', 'uploaded_by_user_id'));
        self::assertFalse(Schema::hasColumn('site_media_assets', 'owner_user_id'));
        self::assertTrue(Schema::hasColumn('user_media_assets', 'owner_user_id'));
        self::assertFalse(Schema::hasColumn('user_media_assets', 'uploaded_by_user_id'));
        self::assertTrue(Schema::hasColumn('user_media_asset_versions', 'owner_user_id'));
        self::assertTrue(Schema::hasColumn('user_media_derivatives', 'owner_user_id'));
        self::assertTrue(Schema::hasColumn('user_media_audit_events', 'owner_user_id'));
    }

    public function test_transfer_lineage_and_audit_history_keep_original_owner_and_actor(): void
    {
        self::assertTrue(Schema::hasColumn('media_asset_transfer_lineages', 'original_owner_user_id'));
        self::assertTrue(Schema::hasColumn('media_asset_transfer_lineages', 'operation_actor_user_id'));
        self::assertTrue(Schema::hasColumn('media_asset_transfer_lineages', 'source_library'));
        self::assertTrue(Schema::hasColumn('media_asset_transfer_lineages', 'destination_library'));
        self::assertTrue(Schema::hasColumn('site_media_audit_events', 'actor_user_id'));
        self::assertTrue(Schema::hasColumn('site_media_audit_events', 'action'));
        self::assertTrue(Schema::hasColumn('user_media_audit_events', 'actor_user_id'));
        self::assertTrue(Schema::hasColumn('user_media_audit_events', 'owner_user_id'));
        self::assertTrue(Schema::hasColumn('user_media_audit_events', 'action'));
    }
}
