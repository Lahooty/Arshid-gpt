<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PrepareAutomationCampaignRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchDueAutomationCampaignRuns extends Command
{
    protected $signature = 'automation:dispatch-due-runs {--limit=100}';

    protected $description = 'Queue due automation campaign runs for preparation';

    public function handle(): int
    {
        $limit = max(1, min((int) $this->option('limit'), 500));
        $runIds = DB::transaction(function () use ($limit): array {
            $rows = DB::table('automation_campaign_runs as runs')
                ->join('automation_campaigns as campaigns', function ($join): void {
                    $join->on('campaigns.id', '=', 'runs.campaign_id')
                        ->on('campaigns.tenant_id', '=', 'runs.tenant_id');
                })
                ->where('campaigns.status', 'active')
                ->whereColumn('campaigns.version', 'runs.campaign_version')
                ->where('runs.scheduled_for', '<=', now())
                ->where(function ($query): void {
                    $query->where('runs.status', 'pending')
                        ->orWhere(function ($stale): void {
                            $stale->where('runs.status', 'queued')
                                ->where('runs.queued_at', '<=', now()->subMinutes(5));
                        });
                })
                ->orderBy('runs.scheduled_for')
                ->orderBy('runs.id')
                ->limit($limit)
                ->lock('for update skip locked')
                ->select(['runs.id', 'runs.tenant_id'])
                ->get();

            $selected = [];
            foreach ($rows as $row) {
                DB::table('automation_campaign_runs')
                    ->where('tenant_id', $row->tenant_id)
                    ->where('id', $row->id)
                    ->whereIn('status', ['pending', 'queued'])
                    ->update([
                        'status' => 'queued',
                        'queued_at' => now(),
                        'updated_at' => now(),
                    ]);
                $selected[] = ['id' => (string) $row->id, 'tenant_id' => (string) $row->tenant_id];
            }

            return $selected;
        });

        $dispatched = 0;
        foreach ($runIds as $run) {
            try {
                PrepareAutomationCampaignRun::dispatch($run['tenant_id'], $run['id']);
                $dispatched++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->info("Queued {$dispatched} automation campaign runs.");

        return $dispatched === count($runIds) ? self::SUCCESS : self::FAILURE;
    }
}
