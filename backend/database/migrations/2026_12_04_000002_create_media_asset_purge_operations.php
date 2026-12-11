<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_asset_purge_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('operation_key', 64)->unique();
            $table->string('library', 16);
            $table->string('tenant_id', 100);
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->unsignedBigInteger('asset_id');
            $table->string('request_id', 100)->nullable();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->boolean('bypass_retention')->default(false);
            $table->string('status', 24)->default('pending');
            $table->json('path_manifest')->nullable();
            $table->json('deleted_paths')->default('[]');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at')->nullable()->index();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'available_at', 'updated_at'], 'media_purge_recovery_lookup');
            $table->index(['tenant_id', 'library', 'asset_id'], 'media_purge_asset_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_asset_purge_operations');
    }
};
