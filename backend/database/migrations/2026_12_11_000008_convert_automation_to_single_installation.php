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
        foreach (['automation_campaigns', 'automation_campaign_audit_events', 'automation_campaign_runs'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                throw new RuntimeException(
                    'Automation single-installation migration aborted: expected legacy table/tenant column is missing: '.$tableName.'.',
                );
            }
        }

        // A tenant-scoped unique key can collide after tenant scope is removed.
        // Abort before changing any table; never discard or merge run history.
        $duplicateKey = DB::table('automation_campaign_runs')
            ->select('idempotency_key')
            ->groupBy('idempotency_key')
            ->havingRaw('COUNT(*) > 1')
            ->value('idempotency_key');

        if ($duplicateKey !== null) {
            throw new RuntimeException(
                'Automation single-installation migration aborted: duplicate run idempotency keys exist. '
                .'No automation records were changed; reconcile the duplicate keys explicitly before retrying.',
            );
        }

        Schema::table('automation_campaigns', function (Blueprint $table): void {
            $table->dropIndex('automation_campaign_status_schedule_idx');
            $table->dropIndex('automation_campaign_trigger_idx');
            $table->dropColumn('tenant_id');
        });

        Schema::table('automation_campaign_audit_events', function (Blueprint $table): void {
            $table->dropIndex('automation_campaign_audit_time_idx');
            $table->dropIndex('automation_campaign_audit_campaign_idx');
            $table->dropColumn('tenant_id');
        });

        Schema::table('automation_campaign_runs', function (Blueprint $table): void {
            $table->dropUnique('automation_run_idempotency_unique');
            $table->dropIndex('automation_run_due_idx');
            $table->dropIndex('automation_run_campaign_version_idx');
            $table->dropColumn('tenant_id');
        });

        Schema::table('automation_campaigns', function (Blueprint $table): void {
            $table->index(['status', 'starts_at'], 'automation_campaign_status_schedule_idx');
            $table->index(['trigger_type', 'status'], 'automation_campaign_trigger_idx');
        });

        Schema::table('automation_campaign_audit_events', function (Blueprint $table): void {
            $table->index(['occurred_at'], 'automation_campaign_audit_time_idx');
            $table->index(['campaign_id', 'occurred_at'], 'automation_campaign_audit_campaign_idx');
        });

        Schema::table('automation_campaign_runs', function (Blueprint $table): void {
            $table->unique('idempotency_key', 'automation_run_idempotency_unique');
            $table->index(['status', 'scheduled_for'], 'automation_run_due_idx');
            $table->index(['campaign_id', 'campaign_version'], 'automation_run_campaign_version_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('automation_campaigns')
            || ! Schema::hasTable('automation_campaign_audit_events')
            || ! Schema::hasTable('automation_campaign_runs')) {
            return;
        }

        // The former tenant assignment cannot be reconstructed after conversion.
        // Restoring the old columns with one installation marker preserves rows,
        // but does not recreate the historical tenant partitioning.
        Schema::table('automation_campaign_runs', function (Blueprint $table): void {
            $table->dropUnique('automation_run_idempotency_unique');
            $table->dropIndex('automation_run_due_idx');
            $table->dropIndex('automation_run_campaign_version_idx');
            $table->string('tenant_id', 100)->default('primary');
        });

        Schema::table('automation_campaign_audit_events', function (Blueprint $table): void {
            $table->dropIndex('automation_campaign_audit_time_idx');
            $table->dropIndex('automation_campaign_audit_campaign_idx');
            $table->string('tenant_id', 100)->default('primary');
        });

        Schema::table('automation_campaigns', function (Blueprint $table): void {
            $table->dropIndex('automation_campaign_status_schedule_idx');
            $table->dropIndex('automation_campaign_trigger_idx');
            $table->string('tenant_id', 100)->default('primary');
        });

        Schema::table('automation_campaigns', function (Blueprint $table): void {
            $table->index(['tenant_id', 'status', 'starts_at'], 'automation_campaign_status_schedule_idx');
            $table->index(['tenant_id', 'trigger_type'], 'automation_campaign_trigger_idx');
        });

        Schema::table('automation_campaign_audit_events', function (Blueprint $table): void {
            $table->index(['tenant_id', 'occurred_at'], 'automation_campaign_audit_time_idx');
            $table->index(['tenant_id', 'campaign_id'], 'automation_campaign_audit_campaign_idx');
        });

        Schema::table('automation_campaign_runs', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'idempotency_key'], 'automation_run_idempotency_unique');
            $table->index(['tenant_id', 'status', 'scheduled_for'], 'automation_run_due_idx');
            $table->index(['tenant_id', 'campaign_id', 'campaign_version'], 'automation_run_campaign_version_idx');
        });
    }
};
