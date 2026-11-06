<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use JsonException;

final class PrepareAutomationCampaignRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly string $tenantId,
        public readonly string $runId,
    ) {
        $this->onQueue('automation');
    }

    /**
     * Freeze the exact campaign version into the run before execution.
     *
     * @throws JsonException
     */
    public function handle(): void
    {
        DB::transaction(function (): void {
            $run = DB::table('automation_campaign_runs')
                ->where('tenant_id', $this->tenantId)
                ->where('id', $this->runId)
                ->lockForUpdate()
                ->first();

            if ($run === null || $run->status !== 'queued') {
                return;
            }

            $campaign = DB::table('automation_campaigns')
                ->where('tenant_id', $this->tenantId)
                ->where('id', $run->campaign_id)
                ->lockForUpdate()
                ->first();

            if ($campaign === null
                || $campaign->status !== 'active'
                || (int) $campaign->version !== (int) $run->campaign_version) {
                DB::table('automation_campaign_runs')
                    ->where('tenant_id', $this->tenantId)
                    ->where('id', $this->runId)
                    ->where('status', 'queued')
                    ->update([
                        'status' => 'cancelled',
                        'finished_at' => now(),
                        'failure_code' => 'campaign_unavailable_or_version_changed',
                        'updated_at' => now(),
                    ]);

                return;
            }

            $snapshot = json_decode((string) $run->execution_snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($snapshot)) {
                throw new JsonException('Automation run snapshot must be a JSON object.');
            }

            $snapshot['campaign'] = [
                'id' => (string) $campaign->id,
                'version' => (int) $campaign->version,
                'trigger_type' => (string) $campaign->trigger_type,
                'trigger_config' => json_decode((string) $campaign->trigger_config, true, 512, JSON_THROW_ON_ERROR),
                'audience_config' => json_decode((string) $campaign->audience_config, true, 512, JSON_THROW_ON_ERROR),
                'channels' => json_decode((string) $campaign->channels, true, 512, JSON_THROW_ON_ERROR),
                'template_snapshot' => json_decode((string) $campaign->template_snapshot, true, 512, JSON_THROW_ON_ERROR),
                'timezone' => (string) $campaign->timezone,
            ];

            DB::table('automation_campaign_runs')
                ->where('tenant_id', $this->tenantId)
                ->where('id', $this->runId)
                ->where('status', 'queued')
                ->update([
                    'execution_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'status' => 'ready',
                    'prepared_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }
}
