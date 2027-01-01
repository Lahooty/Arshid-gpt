<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // This historical reconciliation can also be invoked after the
        // single-installation migration has removed the legacy tenant columns.
        $lineagesHaveTenantId = Schema::hasColumn('media_asset_transfer_lineages', 'tenant_id');
        $auditHasTenantId = Schema::hasColumn('user_media_audit_events', 'tenant_id');
        $userAssetsHaveTenantId = Schema::hasColumn('user_media_assets', 'tenant_id');

        DB::table('media_asset_transfer_lineages')
            ->where('destination_library', 'site')
            ->where('source_library', 'user')
            ->orderBy('id')
            ->chunkById(500, function ($lineages) use ($lineagesHaveTenantId, $auditHasTenantId, $userAssetsHaveTenantId): void {
                foreach ($lineages as $lineage) {
                    $auditQuery = DB::table('user_media_audit_events')
                        ->when($lineagesHaveTenantId && $auditHasTenantId, static fn ($query) => $query->where('tenant_id', $lineage->tenant_id))
                        ->where('action', 'asset.transferred_to_site_media')
                        ->whereNotNull('owner_user_id')
                        ->where('metadata->source_asset_id', (string) $lineage->source_asset_id);

                    if ($lineage->request_id !== null) {
                        $auditQuery->where('request_id', $lineage->request_id);
                    }

                    $originalOwnerId = $auditQuery
                        ->orderBy('created_at')
                        ->orderBy('id')
                        ->value('owner_user_id');

                    if ($originalOwnerId === null) {
                        $originalOwnerId = DB::table('user_media_assets')
                            ->when($lineagesHaveTenantId && $userAssetsHaveTenantId, static fn ($query) => $query->where('tenant_id', $lineage->tenant_id))
                            ->where('id', $lineage->source_asset_id)
                            ->value('owner_user_id');
                    }

                    DB::table('media_asset_transfer_lineages')
                        ->where('id', $lineage->id)
                        ->update([
                            'source_owner_user_id' => $originalOwnerId,
                            'original_owner_user_id' => $originalOwnerId,
                            'updated_at' => now(),
                        ]);
                }
            });

        DB::table('media_asset_transfer_lineages')
            ->where('destination_library', 'user')
            ->where('source_library', 'site')
            ->orderBy('id')
            ->chunkById(500, function ($lineages) use ($lineagesHaveTenantId, $userAssetsHaveTenantId): void {
                foreach ($lineages as $lineage) {
                    $sourceSiteLineage = DB::table('media_asset_transfer_lineages')
                        ->when($lineagesHaveTenantId, static fn ($query) => $query->where('tenant_id', $lineage->tenant_id))
                        ->where('destination_library', 'site')
                        ->where('destination_asset_id', $lineage->source_asset_id)
                        ->first();

                    $originalOwnerId = $sourceSiteLineage !== null
                        && $sourceSiteLineage->source_library === 'user'
                        && $sourceSiteLineage->original_owner_user_id !== null
                            ? (int) $sourceSiteLineage->original_owner_user_id
                            : null;

                    $destinationOwnerId = DB::table('user_media_assets')
                        ->when($lineagesHaveTenantId && $userAssetsHaveTenantId, static fn ($query) => $query->where('tenant_id', $lineage->tenant_id))
                        ->where('id', $lineage->destination_asset_id)
                        ->value('owner_user_id');

                    DB::table('media_asset_transfer_lineages')
                        ->where('id', $lineage->id)
                        ->update([
                            'source_owner_user_id' => $originalOwnerId,
                            'destination_owner_user_id' => $destinationOwnerId ?? $lineage->destination_owner_user_id,
                            'original_owner_user_id' => $originalOwnerId,
                            'updated_at' => now(),
                        ]);
                }
            });
    }

    public function down(): void
    {
        // Intentionally irreversible: restoring metadata-derived ownership would reintroduce the security flaw.
    }
};
