<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_asset_transfer_lineages', function (Blueprint $table): void {
            $table->uuid('transfer_operation_key')->nullable()->index('media_transfer_lineage_operation_key');
        });

        Schema::table('media_asset_purge_operations', function (Blueprint $table): void {
            $table->uuid('transfer_operation_key')->nullable()->index('media_purge_transfer_operation_key');
        });

        Schema::create('media_asset_transfer_operation_leases', function (Blueprint $table): void {
            $table->uuid('operation_key')->primary();
            $table->timestampTz('heartbeat_at');
            $table->timestampTz('lease_expires_at')->index();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_asset_transfer_operation_leases');
        Schema::table('media_asset_purge_operations', function (Blueprint $table): void {
            $table->dropIndex('media_purge_transfer_operation_key');
            $table->dropColumn('transfer_operation_key');
        });
        Schema::table('media_asset_transfer_lineages', function (Blueprint $table): void {
            $table->dropIndex('media_transfer_lineage_operation_key');
            $table->dropColumn('transfer_operation_key');
        });
    }
};
