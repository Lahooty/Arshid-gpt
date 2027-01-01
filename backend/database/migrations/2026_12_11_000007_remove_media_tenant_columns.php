<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const INDEXES = [
        'site_media_folders' => ['site_media_folders_tenant_id_parent_id_sort_order_index', 'site_media_folder_context_idx'],
        'site_media_assets' => ['site_media_assets_tenant_id_folder_id_created_at_index', 'site_media_assets_tenant_id_mime_type_created_at_index', 'site_media_source_checksum_idx'],
        'site_media_asset_versions' => [],
        'site_media_derivatives' => ['site_media_derivatives_tenant_id_asset_id_variant_index'],
        'site_media_usages' => ['site_media_usages_tenant_id_content_type_content_id_index', 'site_media_usages_tenant_id_asset_id_index'],
        'site_media_watermark_presets' => ['site_media_watermark_presets_tenant_id_folder_id_is_default_index'],
        'site_media_audit_events' => ['site_media_audit_events_tenant_id_action_created_at_index'],
        'user_media_folders' => ['user_media_folders_tenant_id_owner_user_id_parent_id_sort_order_index', 'user_media_folder_context_idx'],
        'user_media_assets' => ['user_media_assets_tenant_id_owner_user_id_folder_id_created_at_index', 'user_media_assets_tenant_id_owner_user_id_mime_type_created_at_index', 'user_media_source_checksum_idx'],
        'user_media_asset_versions' => [],
        'user_media_derivatives' => ['user_media_derivative_lookup'],
        'user_media_watermark_presets' => ['user_media_watermark_presets_tenant_id_owner_user_id_is_default_index'],
        'user_media_audit_events' => ['user_media_audit_lookup'],
        'media_asset_transfer_lineages' => ['media_asset_transfer_lineage_destination_lookup', 'media_asset_transfer_lineage_source_lookup'],
        'media_asset_purge_operations' => ['media_purge_asset_lookup'],
        'media_malware_scan_records' => ['malware_scan_scope_status_idx'],
        'media_upload_idempotencies' => ['media_upload_idempotency_asset_idx'],
        'site_media_library_settings' => [],
        'user_media_library_settings' => [],
        'site_media_processing_settings' => [],
        'site_media_processing_setting_events' => ['site_media_processing_setting_events_tenant_id_index', 'site_media_processing_setting_events_tenant_id_created_at_index'],
        'user_media_processing_settings' => [],
        'user_media_processing_setting_events' => ['user_media_processing_setting_events_tenant_id_index', 'user_media_processing_setting_events_tenant_id_created_at_index'],
    ];

    /** @var array<string, list<string>> */
    private const UNIQUE_CONSTRAINTS = [
        'site_media_folders' => ['site_media_folder_parent_slug_unique'],
        'site_media_assets' => ['site_media_upload_key_unique'],
        'site_media_asset_versions' => ['site_media_asset_versions_tenant_id_asset_id_version_number_unique'],
        'site_media_usages' => ['site_media_usage_placement_unique'],
        'user_media_folders' => ['user_media_folder_parent_slug_unique'],
        'user_media_assets' => ['user_media_upload_key_unique'],
        'user_media_asset_versions' => ['user_media_version_unique'],
        'media_asset_transfer_lineages' => ['media_asset_transfer_transition_unique'],
        'media_upload_idempotencies' => ['media_upload_idempotency_scope_unique'],
        'site_media_library_settings' => ['site_media_settings_tenant_unique'],
        'user_media_library_settings' => ['user_media_settings_owner_unique'],
        'site_media_processing_settings' => ['site_media_processing_settings_tenant_id_unique'],
        'user_media_processing_settings' => ['user_media_processing_settings_tenant_id_unique'],
    ];

    public function up(): void
    {
        $this->consolidateSingleInstallationRows();

        foreach (self::UNIQUE_CONSTRAINTS as $tableName => $constraints) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($constraints): void {
                foreach ($constraints as $constraint) {
                    $table->dropUnique($constraint);
                }
            });
        }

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

        Schema::table('media_malware_scan_records', function (Blueprint $table): void {
            $table->index(['library', 'status', 'created_at'], 'malware_scan_single_install_status_idx');
        });
        Schema::table('site_media_folders', function (Blueprint $table): void {
            $table->unique(['parent_id', 'slug'], 'site_media_folder_parent_slug_single_site_unique');
            $table->index(['parent_id', 'sort_order']);
        });
        Schema::table('site_media_assets', function (Blueprint $table): void {
            $table->unique('upload_key', 'site_media_upload_key_single_site_unique');
            $table->index(['folder_id', 'created_at']);
            $table->index(['mime_type', 'created_at']);
            $table->index('source_checksum_sha256', 'site_media_source_checksum_single_site_idx');
        });
        Schema::table('site_media_asset_versions', function (Blueprint $table): void {
            $table->unique(['asset_id', 'version_number'], 'site_media_version_single_site_unique');
        });
        Schema::table('site_media_derivatives', function (Blueprint $table): void {
            $table->index(['asset_id', 'variant'], 'site_media_derivative_single_site_lookup');
        });
        Schema::table('site_media_usages', function (Blueprint $table): void {
            $table->unique(['asset_id', 'content_type', 'content_id', 'usage_key'], 'site_media_usage_single_site_unique');
            $table->index('asset_id', 'site_media_usage_asset_lookup');
        });
        Schema::table('site_media_watermark_presets', function (Blueprint $table): void {
            $table->index(['folder_id', 'is_default'], 'site_media_watermark_single_site_lookup');
        });
        Schema::table('site_media_audit_events', function (Blueprint $table): void {
            $table->index(['action', 'created_at'], 'site_media_audit_single_site_lookup');
        });
        Schema::table('user_media_folders', function (Blueprint $table): void {
            $table->unique(['owner_user_id', 'parent_id', 'slug'], 'user_media_folder_owner_parent_slug_unique');
            $table->index(['owner_user_id', 'parent_id', 'sort_order'], 'user_media_folder_owner_parent_sort_idx');
        });
        Schema::table('user_media_assets', function (Blueprint $table): void {
            $table->unique(['owner_user_id', 'upload_key'], 'user_media_upload_owner_key_unique');
            $table->index(['owner_user_id', 'folder_id', 'created_at'], 'user_media_owner_folder_created_idx');
            $table->index(['owner_user_id', 'mime_type', 'created_at'], 'user_media_owner_mime_created_idx');
            $table->index(['owner_user_id', 'source_checksum_sha256'], 'user_media_source_checksum_single_site_idx');
        });
        Schema::table('user_media_asset_versions', function (Blueprint $table): void {
            $table->unique(['owner_user_id', 'asset_id', 'version_number'], 'user_media_version_owner_asset_unique');
        });
        Schema::table('user_media_derivatives', function (Blueprint $table): void {
            $table->index(['owner_user_id', 'asset_id', 'variant'], 'user_media_derivative_owner_lookup');
        });
        Schema::table('user_media_watermark_presets', function (Blueprint $table): void {
            $table->index(['owner_user_id', 'is_default'], 'user_media_watermark_owner_default_idx');
        });
        Schema::table('user_media_audit_events', function (Blueprint $table): void {
            $table->index(['owner_user_id', 'action', 'created_at'], 'user_media_audit_owner_lookup');
        });
        Schema::table('media_asset_transfer_lineages', function (Blueprint $table): void {
            $table->unique(['lineage_id', 'destination_library', 'source_library', 'source_asset_id'], 'media_transfer_single_install_unique');
            $table->index(['destination_library', 'destination_asset_id'], 'media_transfer_destination_lookup');
            $table->index(['source_library', 'source_asset_id'], 'media_transfer_source_lookup');
        });
        Schema::table('media_upload_idempotencies', function (Blueprint $table): void {
            $table->unique(['library', 'owner_scope', 'idempotency_key'], 'media_upload_single_install_unique');
            $table->index(['library', 'asset_id'], 'media_upload_single_install_asset_idx');
        });
        Schema::table('media_asset_purge_operations', function (Blueprint $table): void {
            $table->index(['status', 'available_at', 'updated_at'], 'media_purge_single_install_lookup');
            $table->index(['library', 'asset_id'], 'media_purge_asset_single_install_lookup');
        });
        Schema::table('site_media_processing_setting_events', function (Blueprint $table): void {
            $table->index('created_at', 'site_media_processing_events_created_idx');
        });
        Schema::table('user_media_processing_setting_events', function (Blueprint $table): void {
            $table->index('created_at', 'user_media_processing_events_created_idx');
        });
        Schema::table('user_media_library_settings', function (Blueprint $table): void {
            $table->unique('owner_user_id', 'user_media_settings_owner_single_install_unique');
        });
    }


    private function consolidateSingleInstallationRows(): void
    {
        // Removing the tenant discriminator can make formerly distinct keys
        // collide. Never delete, rename, or null out media/history rows to make
        // the new unique indexes fit. Abort before schema changes instead.
        $checks = [
            ['site_media_library_settings', ['id']],
            ['site_media_processing_settings', ['id']],
            ['user_media_processing_settings', ['owner_user_id']],
            ['user_media_library_settings', ['owner_user_id']],
            ['site_media_assets', ['upload_key']],
            ['user_media_assets', ['owner_user_id', 'upload_key']],
            ['media_upload_idempotencies', ['library', 'owner_scope', 'idempotency_key']],
            ['site_media_usages', ['asset_id', 'content_type', 'content_id', 'usage_key']],
            ['site_media_folders', ['parent_id', 'slug']],
            ['user_media_folders', ['owner_user_id', 'parent_id', 'slug']],
            ['site_media_asset_versions', ['asset_id', 'version_number']],
            ['user_media_asset_versions', ['owner_user_id', 'asset_id', 'version_number']],
            ['media_asset_transfer_lineages', ['lineage_id', 'destination_library', 'source_library', 'source_asset_id']],
        ];

        foreach ($checks as [$table, $columns]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $columns[0])) {
                continue;
            }

            $query = DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1');
            if (in_array('upload_key', $columns, true) || in_array('idempotency_key', $columns, true)) {
                $query->whereNotNull(in_array('upload_key', $columns, true) ? 'upload_key' : 'idempotency_key');
            }

            if ($query->exists()) {
                throw new RuntimeException(
                    'Cannot remove media tenant scope: duplicate key values exist in '
                    .$table.' for ['.implode(', ', $columns).']. '
                    .'No media, settings, idempotency, usage, version, or audit rows were changed. '
                    .'Reconcile the conflicting keys explicitly and rerun migrations.',
                );
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Media libraries are single-installation data. Restoring tenant_id requires a deliberate data migration.');
    }
};
