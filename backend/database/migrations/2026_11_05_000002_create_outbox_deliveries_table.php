<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('outbox_message_id');
            $table->uuid('tenant_id')->index();
            $table->string('channel', 32);
            $table->timestampTz('available_at')->index();
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('status', 20)->default('pending');
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->foreign('outbox_message_id')
                ->references('id')
                ->on('outbox_messages')
                ->cascadeOnDelete();

            $table->unique(['outbox_message_id', 'channel']);
            $table->index(['status', 'available_at', 'updated_at']);
            $table->index(['tenant_id', 'channel', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_deliveries');
    }
};
