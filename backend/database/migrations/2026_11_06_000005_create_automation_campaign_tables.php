<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_campaigns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 100);
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('trigger_type', 20);
            $table->json('trigger_config');
            $table->json('audience_config');
            $table->json('channels');
            $table->json('template_snapshot');
            $table->string('timezone', 64)->default('UTC');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'starts_at'], 'automation_campaign_status_schedule_idx');
            $table->index(['tenant_id', 'trigger_type'], 'automation_campaign_trigger_idx');
        });

        Schema::create('automation_campaign_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->uuid('campaign_id');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_key', 100);
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'occurred_at'], 'automation_campaign_audit_time_idx');
            $table->index(['tenant_id', 'campaign_id'], 'automation_campaign_audit_campaign_idx');
        });

        Schema::create('automation_campaign_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 100);
            $table->uuid('campaign_id');
            $table->unsignedInteger('campaign_version');
            $table->string('idempotency_key', 190);
            $table->timestamp('scheduled_for');
            $table->string('status', 20)->default('pending');
            $table->json('execution_snapshot');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('failure_code', 100)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key'], 'automation_run_idempotency_unique');
            $table->index(['tenant_id', 'status', 'scheduled_for'], 'automation_run_due_idx');
            $table->index(['tenant_id', 'campaign_id', 'campaign_version'], 'automation_run_campaign_version_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_campaign_runs');
        Schema::dropIfExists('automation_campaign_audit_events');
        Schema::dropIfExists('automation_campaigns');
    }
};
