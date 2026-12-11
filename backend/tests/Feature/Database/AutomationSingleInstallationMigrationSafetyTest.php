<?php

declare(strict_types=1);

namespace Tests\\Feature\\Database;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use Tests\\TestCase;

final class AutomationSingleInstallationMigrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversion_aborts_and_preserves_run_history_when_idempotency_keys_collide(): void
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

        DB::table('automation_campaign_runs')->insert([
            [
                'id' => '11111111-1111-4111-8111-111111111111',
                'tenant_id' => 'legacy-installation-a',
                'campaign_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'campaign_version' => 1,
                'idempotency_key' => 'same-legacy-key',
                'scheduled_for' => now(),
                'status' => 'pending',
                'execution_snapshot' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => '22222222-2222-4222-8222-222222222222',
                'tenant_id' => 'legacy-installation-b',
                'campaign_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'campaign_version' => 1,
                'idempotency_key' => 'same-legacy-key',
                'scheduled_for' => now(),
                'status' => 'pending',
                'execution_snapshot' => '{}',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $migration = require database_path('migrations/2026_12_11_000008_convert_automation_to_single_installation.php');

        try {
            $migration->up();
            self::fail('Migration must stop when idempotency keys would collide.');
        } catch (\\RuntimeException $exception) {
            self::assertStringContainsString('No automation records were changed', $exception->getMessage());
        }

        self::assertSame(2, DB::table('automation_campaign_runs')->count());
        self::assertTrue(Schema::hasColumn('automation_campaign_runs', 'tenant_id'));
        self::assertTrue(Schema::hasColumn('automation_campaigns', 'tenant_id'));
        self::assertTrue(Schema::hasColumn('automation_campaign_audit_events', 'tenant_id'));
    }
}
