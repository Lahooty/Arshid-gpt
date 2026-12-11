<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_consumer_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('consumer', 150);
            $table->uuid('message_id');
            $table->string('tenant_id', 64);
            $table->timestampTz('processed_at');
            $table->timestampsTz();

            $table->unique(['consumer', 'message_id'], 'integration_consumer_receipts_consumer_message_unique');
            $table->index(['tenant_id', 'processed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_consumer_receipts');
    }
};
