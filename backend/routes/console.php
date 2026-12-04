<?php

use App\Infrastructure\EventBus\OutboxRelay;
use App\Jobs\CleanupMediaTransferSnapshot;
use App\Jobs\PurgeMediaAsset;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('event-bus:relay {--limit=100}', function (OutboxRelay $relay) {
    $published = $relay->relay((int) $this->option('limit'));

    $this->info("Published {$published} outbox deliveries.");
})->purpose('Publish due transactional outbox deliveries');

Artisan::command('media:reconcile-purges {--limit=100}', function () {
    $limit = max(1, min(500, (int) $this->option('limit')));
    $operations = DB::transaction(function () use ($limit): array {
        $now = now();
        $staleQueuedBefore = $now->copy()->subMinutes(5);
        $rows = DB::table('media_asset_purge_operations')
            ->whereIn('status', ['pending', 'waiting_retention', 'retryable', 'failed', 'deleting', 'queued', 'rollback_cleanup_pending', 'rollback_cleanup_failed'])
            ->whereRaw('(available_at IS NULL OR available_at <= ?)', [$now])
            ->whereRaw("(status <> 'queued' OR updated_at <= ?)", [$staleQueuedBefore])
            ->orderBy('updated_at')
            ->limit($limit)
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            if (! in_array((string) $row->status, ['rollback_cleanup_pending', 'rollback_cleanup_failed'], true)) {
                DB::table('media_asset_purge_operations')->where('id', $row->id)->update([
                    'status' => 'queued',
                    'updated_at' => $now,
                ]);
            }
        }

        return $rows->all();
    });

    $dispatched = 0;
    foreach ($operations as $operation) {
        try {
            if (in_array((string) $operation->status, ['rollback_cleanup_pending', 'rollback_cleanup_failed'], true)) {
                CleanupMediaTransferSnapshot::dispatch((string) $operation->operation_key);
                $dispatched++;
                continue;
            }

            PurgeMediaAsset::dispatch(
                (string) $operation->library,
                (string) $operation->tenant_id,
                (int) ($operation->owner_user_id ?? $operation->actor_user_id ?? 0),
                (int) $operation->asset_id,
                $operation->request_id !== null ? (string) $operation->request_id : null,
                $operation->actor_user_id !== null ? (int) $operation->actor_user_id : null,
                (bool) $operation->bypass_retention,
                (string) $operation->operation_key,
            );
            $dispatched++;
        } catch (Throwable $exception) {
            $recoveryStatus = in_array((string) $operation->status, ['rollback_cleanup_pending', 'rollback_cleanup_failed'], true)
                ? 'rollback_cleanup_pending'
                : 'retryable';
            DB::table('media_asset_purge_operations')->where('id', $operation->id)->update([
                'status' => $recoveryStatus,
                'available_at' => now()->addMinute(),
                'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                'updated_at' => now(),
            ]);
        }
    }

    $this->info("Dispatched {$dispatched} media purge recovery operations.");
})->purpose('Recover pending and partially completed media purges');

Schedule::command('event-bus:relay --limit=100')
    ->everyTenSeconds()
    ->withoutOverlapping();

Schedule::command('media:reconcile-purges --limit=100')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('automation:dispatch-due-runs --limit=100')
    ->everyMinute()
    ->withoutOverlapping();
