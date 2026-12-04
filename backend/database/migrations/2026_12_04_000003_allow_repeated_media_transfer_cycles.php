<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_asset_transfer_lineages', function (Blueprint $table): void {
            $table->dropUnique('media_asset_transfer_lineage_destination_unique');
            $table->unique(
                ['tenant_id', 'lineage_id', 'destination_library', 'source_library', 'source_asset_id'],
                'media_asset_transfer_transition_unique',
            );
        });
    }

    public function down(): void
    {
        $hasRepeatedDestination = DB::table('media_asset_transfer_lineages')
            ->select(['tenant_id', 'lineage_id', 'destination_library'])
            ->groupBy('tenant_id', 'lineage_id', 'destination_library')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasRepeatedDestination) {
            throw new RuntimeException(
                'Cannot restore one-destination-per-library lineage uniqueness while repeated move history exists.',
            );
        }

        Schema::table('media_asset_transfer_lineages', function (Blueprint $table): void {
            $table->dropUnique('media_asset_transfer_transition_unique');
            $table->unique(
                ['tenant_id', 'lineage_id', 'destination_library'],
                'media_asset_transfer_lineage_destination_unique',
            );
        });
    }
};
