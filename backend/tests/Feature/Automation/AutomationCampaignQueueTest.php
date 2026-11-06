<?php

declare(strict_types=1);

namespace Tests\\Feature\\Automation;

use App\\Jobs\\PrepareAutomationCampaignRun;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Carbon;
use Illuminate\\Support\\Facades\\Artisan;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Queue;
use Illuminate\\Support\\Str;
use Modules\\Identity\\Application\\User\\BootstrapOwner;
use Modules\\Settings\\Domain\\Site\\SiteCountryCode;
use Tests\\TestCase;

final class AutomationCampaignQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_dispatch_command_queues_only_due_runs_for_active_matching_campaign_versions(): void
    {
        Queue::fake();

        $owner = app(BootstrapOwner::class)->execute('Queue Owner', 'automation-queue@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $campaignId = $this->createActiveCampaign($owner->id, $tenantId);

        $dueRunId = $this->createRun($tenantId, $campaignId, 1, 'due-run', now()->subMinute());
        $this->createRun($tenantId, $campaignId, 1, 'future-run', now()->addHour());

        self::assertSame(0, Artisan::call('automation:dispatch-due-runs'));
        $this->assertDatabaseHas('automation_campaign_runs', ['id' => $dueRunId, 'status' => 'queued']);
        $this->assertDatabaseHas('automation_campaign_runs', ['idempotency_key' => 'future-run', 'status' => 'pending']);
        Queue::assertPushed(PrepareAutomationCampaignRun::class, 1);
    }

    public function test_prepare_job_freezes_campaign_configuration_and_is_idempotent(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Prepare Owner', 'automation-prepare@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $campaignId = $this->createActiveCampaign($owner->id, $tenantId);
        $runId = $this->createRun($tenantId, $campaignId, 1, 'prepare-run', now()->subMinute(), 'queued');

        $job = new PrepareAutomationCampaignRun($tenantId, $runId);
        $job->handle();
        $job->handle();

        $run = DB::table('automation_campaign_runs')->where('id', $runId)->first();
        self::assertSame('ready', $run->status);
        self::assertNotNull($run->prepared_at);
        self::assertSame('Asia/Tehran', data_get(json_decode((string) $run->execution_snapshot, true), 'campaign.timezone'));
        self::assertSame(['email'], data_get(json_decode((string) $run->execution_snapshot, true), 'campaign.channels'));
    }

    public function test_prepare_job_cancels_run_when_campaign_version_no_longer_matches(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Stale Owner', 'automation-stale@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $campaignId = $this->createActiveCampaign($owner->id, $tenantId);
        DB::table('automation_campaigns')->where('id', $campaignId)->update(['version' => 2]);
        $runId = $this->createRun($tenantId, $campaignId, 1, 'stale-run', now()->subMinute(), 'queued');

        (new PrepareAutomationCampaignRun($tenantId, $runId))->handle();

        $this->assertDatabaseHas('automation_campaign_runs', [
            'id' => $runId,
            'status' => 'cancelled',
            'failure_code' => 'campaign_unavailable_or_version_changed',
        ]);
    }

    private function createActiveCampaign(int $ownerId, string $tenantId): string
    {
        $id = (string) Str::uuid();
        DB::table('automation_campaigns')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => 'Queue test campaign',
            'trigger_type' => 'event',
            'trigger_config' => json_encode(['event_type' => 'customer.created'], JSON_THROW_ON_ERROR),
            'audience_config' => json_encode(['segment' => 'all_customers'], JSON_THROW_ON_ERROR),
            'channels' => json_encode(['email'], JSON_THROW_ON_ERROR),
            'template_snapshot' => json_encode(['subject' => 'Welcome', 'body' => 'Hello'], JSON_THROW_ON_ERROR),
            'timezone' => 'Asia/Tehran',
            'status' => 'active',
            'version' => 1,
            'created_by_user_id' => $ownerId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function createRun(
        string $tenantId,
        string $campaignId,
        int $version,
        string $key,
        Carbon $scheduledFor,
        string $status = 'pending',
    ): string {
        $id = (string) Str::uuid();
        DB::table('automation_campaign_runs')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'campaign_id' => $campaignId,
            'campaign_version' => $version,
            'idempotency_key' => $key,
            'scheduled_for' => $scheduledFor,
            'status' => $status,
            'execution_snapshot' => json_encode(['source' => 'test'], JSON_THROW_ON_ERROR),
            'queued_at' => $status === 'queued' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
