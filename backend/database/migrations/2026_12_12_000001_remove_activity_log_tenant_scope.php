<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_activity_logs') || ! Schema::hasColumn('identity_activity_logs', 'tenant_id')) {
            return;
        }

        // Audit rows are retained. Only the legacy tenant discriminator and its
        // tenant-leading indexes are removed.
        Schema::table('identity_activity_logs', function (Blueprint $table): void {
            $table->dropIndex('identity_activity_logs_tenant_id_created_at_index');
            $table->dropIndex('identity_activity_logs_tenant_id_event_key_created_at_index');
            $table->dropColumn('tenant_id');
            $table->index(['created_at']);
            $table->index(['event_key', 'created_at']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('identity_activity_logs') || Schema::hasColumn('identity_activity_logs', 'tenant_id')) {
            return;
        }

        // Restore a nullable compatibility column without inventing tenant values.
        Schema::table('identity_activity_logs', function (Blueprint $table): void {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['event_key', 'created_at']);
            $table->string('tenant_id', 100)->nullable();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'event_key', 'created_at']);
        });
    }
};
