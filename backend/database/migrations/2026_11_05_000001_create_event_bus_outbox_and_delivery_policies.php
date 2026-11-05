<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->index();
            $table->string('event_type', 191);
            $table->unsignedSmallInteger('schema_version')->default(1);
            $table->json('payload');
            $table->string('deduplication_key', 191)->nullable();
            $table->uuid('correlation_id')->nullable();
            $table->uuid('causation_id')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('available_at')->index();
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('status', 20)->default('pending');
            $table->text('last_error')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'deduplication_key']);
            $table->index(['status', 'available_at', 'occurred_at']);
            $table->index(['tenant_id', 'event_type', 'status']);
        });

        foreach (['replication_policies', 'notification_delivery_policies'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->uuid('tenant_id');
                // "*" is the account-wide default; a concrete event type overrides it.
                $table->string('event_type', 191)->default('*');
                $table->string('mode', 32)->default('realtime');
                $table->timestampsTz();

                $table->unique(['tenant_id', 'event_type']);
                $table->index(['tenant_id', 'mode']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_delivery_policies');
        Schema::dropIfExists('replication_policies');
        Schema::dropIfExists('outbox_messages');
    }
};
