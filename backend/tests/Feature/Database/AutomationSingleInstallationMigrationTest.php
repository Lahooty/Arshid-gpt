<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AutomationSingleInstallationMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversion_preserves_campaigns_runs_and_audit_history(): void
    {
        Schema::dropIfExists('automation_campaign_runs');
        Schema::dropIfExists('automation_campaign_audit_events');
        Schema::dropIfExists('automation_campaigns');

        Schema::create('automation_campaigns', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 100);
            $table->string('status', 20)->default('draft');
            $table->string('trigger_type', 20);
            $table->timestamp('starts_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'starts_at'], 'automation_campaign_status_schedule_idx');
            $table->index(['tenant_id', 'trigger_type'], 'automation_campaign_trigger_idx');
        });

        Schema::create('automation_campaign_audit_events', function ($table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->uuid('campaign_id');
            $table->timestamp('occurred_at');
            $table->index(['tenant_id', 'occurred_at'], 'automation_campaign_audit_time_idx');
            $table->index(['tenant_id', 'campaign_id'], 'automation_campaign_audit_campaign_idx');
        });

        Schema::create('automation_campaign_runs', function ($table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 100);
            $table->uuid('campaign_id');
            $table->unsignedInteger('campaign_version');
            $table->string('idempotency_key', 190);
            $table->timestamp('scheduled_for');
            $table->string('status', 20)->default('pending');
            $table->json('execution_snapshot');
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key'], 'automation_run_idempotency_unique');
            $table->index(['tenant_id', 'status', 'scheduled_for'], 'automation_run_due_idx');
            $table->index(['tenant_id', 'campaign_id', 'campaign_version'], 'automation_run_campaign_version_idx');
        });

        $campaignId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        DB::table('automation_campaigns')->insert([
            'id' => $campaignId,
            'tenant_id' => 'legacy-installation-a',
            'status' => 'active',
            'trigger_type' => 'event',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('automation_campaign_audit_events')->insert([
            'tenant_id' => 'legacy-installation-a',
            'campaign_id' => $campaignId,
            'occurred_at' => now(),
        ]);
        DB::table('automation_campaign_runs')->insert([
            'id' => '11111111-1111-4111-8111-111111111111',
            'tenant_id' => 'legacy-installation-a',
            'campaign_id' => $campaignId,
            'campaign_version' => 1,
            'idempotency_key' => 'unique-run-key',
            'scheduled_for' => now(),
            'status' => 'pending',
            'execution_snapshot' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_12_11_000008_convert_automation_to_single_installation.php');
        $migration->up();

        self::assertSame(1, DB::table('automation_campaigns')->count());
        self::assertSame(1, DB::table('automation_campaign_audit_events')->count());
        self::assertSame(1, DB::table('automation_campaign_runs')->count());
        self::assertFalse(Schema::hasColumn('automation_campaigns', 'tenant_id'));
        self::assertFalse(Schema::hasColumn('automation_campaign_audit_events', 'tenant_id'));
        self::assertFalse(Schema::hasColumn('automation_campaign_runs', 'tenant_id'));
        self::assertSame('unique-run-key', DB::table('automation_campaign_runs')->value('idempotency_key'));
    }
}
