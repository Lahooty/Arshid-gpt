<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const INDEXES = [
        'site_media_folders' => ['site_media_folder_parent_slug_unique', 'site_media_folders_tenant_id_parent_id_sort_order_index', 'site_media_folder_context_idx'],
        'site_media_assets' => ['site_media_assets_tenant_id_folder_id_created_at_index', 'site_media_assets_tenant_id_mime_type_created_at_index', 'site_media_upload_key_unique', 'site_media_source_checksum_idx'],
        'site_media_asset_versions' => ['site_media_asset_versions_tenant_id_asset_id_version_number_unique'],
        'site_media_derivatives' => ['site_media_derivatives_tenant_id_asset_id_variant_index'],
        'site_media_usages' => ['site_media_usages_tenant_id_content_type_content_id_index', 'site_media_usages_tenant_id_asset_id_index'],
        'site_media_watermark_presets' => ['site_media_watermark_presets_tenant_id_folder_id_is_default_index'],
        'site_media_audit_events' => ['site_media_audit_events_tenant_id_action_created_at_index'],
        'user_media_folders' => ['user_media_folder_parent_slug_unique', 'user_media_folders_tenant_id_owner_user_id_parent_id_sort_order_index', 'user_media_folder_context_idx'],
        'user_media_assets' => ['user_media_assets_tenant_id_owner_user_id_folder_id_created_at_index', 'user_media_assets_tenant_id_owner_user_id_mime_type_created_at_index', 'user_media_upload_key_unique', 'user_media_source_checksum_idx'],
        'user_media_asset_versions' => ['user_media_version_unique'],
        'user_media_derivatives' => ['user_media_derivative_lookup'],
        'user_media_watermark_presets' => ['user_media_watermark_presets_tenant_id_owner_user_id_is_default_index'],
        'user_media_audit_events' => ['user_media_audit_lookup'],
        'media_asset_transfer_lineages' => ['media_asset_transfer_transition_unique', 'media_asset_transfer_lineage_destination_lookup', 'media_asset_transfer_lineage_source_lookup'],
        'media_asset_purge_operations' => ['media_purge_asset_lookup'],
        'media_upload_idempotencies' => ['media_upload_idempotency_scope_unique', 'media_upload_idempotency_asset_idx'],
        'site_media_library_settings' => ['site_media_settings_tenant_unique'],
        'user_media_library_settings' => ['user_media_settings_owner_unique'],
        'site_media_processing_settings' => ['site_media_processing_settings_tenant_id_unique'],
        'site_media_processing_setting_events' => ['site_media_processing_setting_events_tenant_id_index', 'site_media_processing_setting_events_tenant_id_created_at_index'],
        'user_media_processing_settings' => ['user_media_processing_settings_tenant_id_unique'],
        'user_media_processing_setting_events' => ['user_media_processing_setting_events_tenant_id_index', 'user_media_processing_setting_events_tenant_id_created_at_index'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $tableName => $indexes) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes as $index) {
                    $table->dropIndex($index);
                }
                $table->dropColumn('tenant_id');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Media libraries are single-installation data. Restoring tenant_id requires a deliberate data migration.');
    }
};
