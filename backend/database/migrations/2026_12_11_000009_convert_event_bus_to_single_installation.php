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
        $required = [
            'outbox_messages', 'outbox_deliveries', 'replication_policies',
            'notification_delivery_policies', 'integration_consumer_receipts',
            'integration_aggregate_sequences', 'integration_consumer_aggregate_offsets',
        ];
        foreach ($required as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                throw new RuntimeException("Event-bus single-installation migration aborted: expected tenant-scoped table {$table} is missing.");
            }
        }

        $collisionChecks = [
            ['outbox_messages', 'deduplication_key', 'deduplication_key'],
            ['replication_policies', 'event_type', 'event_type'],
            ['notification_delivery_policies', 'event_type', 'event_type'],
            ['integration_aggregate_sequences', ['aggregate_type', 'aggregate_id'], 'aggregate stream'],
            ['integration_consumer_aggregate_offsets', ['consumer', 'aggregate_type', 'aggregate_id'], 'consumer aggregate offset'],
        ];
        foreach ($collisionChecks as [$table, $columns, $label]) {
            $columns = (array) $columns;
            $query = DB::table($table);
            if ($table === 'outbox_messages') {
                $query->whereNotNull('deduplication_key');
            }
            $duplicate = $query->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1')->first();
            if ($duplicate !== null) {
                throw new RuntimeException(
                    "Event-bus single-installation migration aborted: duplicate {$label} values exist in {$table}. "
                    .'No event, receipt, sequence, or policy row was changed. Resolve the collision explicitly and retry.',
                );
            }
        }

        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->dropUnique('outbox_messages_tenant_id_deduplication_key_unique');
            $table->dropIndex('outbox_messages_tenant_id_index');
            $table->dropIndex('outbox_messages_tenant_id_event_type_status_index');
            $table->dropColumn('tenant_id');
        });
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->unique('deduplication_key', 'outbox_messages_deduplication_key_unique');
        });

        Schema::table('outbox_deliveries', function (Blueprint $table): void {
            $table->dropIndex('outbox_deliveries_tenant_id_index');
            $table->dropIndex('outbox_deliveries_tenant_id_channel_status_index');
            $table->dropIndex('outbox_deliveries_tenant_id_channel_trigger_source_status_index');
            $table->dropColumn('tenant_id');
        });

        foreach (['replication_policies', 'notification_delivery_policies'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->dropUnique($tableName.'_tenant_id_event_type_unique');
                $table->dropIndex($tableName.'_tenant_id_mode_index');
                $table->dropColumn('tenant_id');
            });
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unique('event_type');
            });
        }

        Schema::table('integration_consumer_receipts', function (Blueprint $table): void {
            $table->dropIndex('integration_consumer_receipts_tenant_id_processed_at_index');
            $table->dropColumn('tenant_id');
        });

        Schema::table('integration_aggregate_sequences', function (Blueprint $table): void {
            $table->dropUnique('integration_aggregate_sequence_unique');
            $table->dropColumn('tenant_id');
        });
        Schema::table('integration_aggregate_sequences', function (Blueprint $table): void {
            $table->unique(['aggregate_type', 'aggregate_id'], 'integration_aggregate_sequence_unique');
        });

        Schema::table('integration_consumer_aggregate_offsets', function (Blueprint $table): void {
            $table->dropUnique('integration_consumer_aggregate_offset_unique');
            $table->dropColumn('tenant_id');
        });
        Schema::table('integration_consumer_aggregate_offsets', function (Blueprint $table): void {
            $table->unique(
                ['consumer', 'aggregate_type', 'aggregate_id'],
                'integration_consumer_aggregate_offset_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->dropUnique('outbox_messages_deduplication_key_unique');
            $table->uuid('tenant_id')->nullable()->default('00000000-0000-4000-8000-000000000001');
        });
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'deduplication_key'], 'outbox_messages_tenant_id_deduplication_key_unique');
            $table->index('tenant_id');
            $table->index(['tenant_id', 'event_type', 'status']);
        });

        Schema::table('outbox_deliveries', function (Blueprint $table): void {
            $table->uuid('tenant_id')->nullable()->default('00000000-0000-4000-8000-000000000001');
            $table->index('tenant_id');
            $table->index(['tenant_id', 'channel', 'status']);
            $table->index(['tenant_id', 'channel', 'trigger_source', 'status']);
        });

        foreach (['replication_policies', 'notification_delivery_policies'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropUnique(['event_type']);
                $table->uuid('tenant_id')->nullable()->default('00000000-0000-4000-8000-000000000001');
            });
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->unique(['tenant_id', 'event_type'], $tableName.'_tenant_id_event_type_unique');
                $table->index(['tenant_id', 'mode'], $tableName.'_tenant_id_mode_index');
            });
        }

        Schema::table('integration_consumer_receipts', function (Blueprint $table): void {
            $table->string('tenant_id', 64)->nullable()->default('primary');
            $table->index(['tenant_id', 'processed_at']);
        });

        Schema::table('integration_aggregate_sequences', function (Blueprint $table): void {
            $table->dropUnique('integration_aggregate_sequence_unique');
            $table->uuid('tenant_id')->nullable()->default('00000000-0000-4000-8000-000000000001');
        });
        Schema::table('integration_aggregate_sequences', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'aggregate_type', 'aggregate_id'], 'integration_aggregate_sequence_unique');
        });

        Schema::table('integration_consumer_aggregate_offsets', function (Blueprint $table): void {
            $table->dropUnique('integration_consumer_aggregate_offset_unique');
            $table->uuid('tenant_id')->nullable()->default('00000000-0000-4000-8000-000000000001');
        });
        Schema::table('integration_consumer_aggregate_offsets', function (Blueprint $table): void {
            $table->unique(
                ['consumer', 'tenant_id', 'aggregate_type', 'aggregate_id'],
                'integration_consumer_aggregate_offset_unique',
            );
        });
    }
};
