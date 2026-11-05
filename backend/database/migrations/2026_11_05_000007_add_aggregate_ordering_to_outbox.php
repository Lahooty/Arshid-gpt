<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_aggregate_sequences', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id');
            $table->string('aggregate_type', 120);
            $table->string('aggregate_id', 191);
            $table->unsignedBigInteger('last_version')->default(0);
            $table->timestampsTz();
            $table->unique(['tenant_id', 'aggregate_type', 'aggregate_id'], 'integration_aggregate_sequence_unique');
        });

        Schema::create('integration_consumer_aggregate_offsets', function (Blueprint $table): void {
            $table->id();
            $table->string('consumer', 150);
            $table->uuid('tenant_id');
            $table->string('aggregate_type', 120);
            $table->string('aggregate_id', 191);
            $table->unsignedBigInteger('last_version')->default(0);
            $table->timestampsTz();
            $table->unique(['consumer', 'tenant_id', 'aggregate_type', 'aggregate_id'], 'integration_consumer_aggregate_offset_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_consumer_aggregate_offsets');
        Schema::dropIfExists('integration_aggregate_sequences');
    }
};
