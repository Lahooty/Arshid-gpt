<?php

use App\Infrastructure\EventBus\OutboxRelay;
use App\Jobs\CleanupMediaTransferSnapshot;
use App\Jobs\PurgeMediaAsset;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Modules\Asset\Application\Services\MediaTransferArtifactManifest;
use Modules\Asset\Application\Services\RollbackMediaAssetTransfer;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('media:reconcile-transfer-artifacts {--age=1800}', function (MediaTransferArtifactManifest $manifests) {
    $age = max(600, (int) $this->option('age'));
    $reconciled = $manifests->reconcileStale($age);

    $this->info("Reconciled {$reconciled} stale media transfer artifact journals.");
})->purpose('Clean orphaned media transfer artifacts after interrupted requests');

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
            ->where(function ($query): void {
                $query->whereIn('status', ['pending', 'waiting_retention', 'retryable', 'failed', 'deleting', 'queued', 'rollback_cleanup_pending', 'rollback_cleanup_failed', 'rollback_failed'])
                    ->orWhere(function ($blocked): void {
                        $blocked->where('status', 'blocked')->whereExists(function ($lineage): void {
                            $lineage->select(DB::raw(1))
                                ->from('media_asset_transfer_lineages')
                                ->whereColumn('media_asset_transfer_lineages.tenant_id', 'media_asset_purge_operations.tenant_id')
                                ->whereColumn('media_asset_transfer_lineages.source_library', 'media_asset_purge_operations.library')
                                ->whereColumn('media_asset_transfer_lineages.source_asset_id', 'media_asset_purge_operations.asset_id')
                                ->where('media_asset_transfer_lineages.operation', 'move');
                        });
                    });
            })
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
        $lineage = null;
        try {
            if (in_array((string) $operation->status, ['rollback_cleanup_pending', 'rollback_cleanup_failed'], true)) {
                CleanupMediaTransferSnapshot::dispatch((string) $operation->operation_key);
                $dispatched++;

                continue;
            }

            $lineageQuery = DB::table('media_asset_transfer_lineages')
                ->where('tenant_id', (string) $operation->tenant_id)
                ->where('source_library', (string) $operation->library)
                ->where('source_asset_id', (int) $operation->asset_id)
                ->where('operation', 'move');
            if ($operation->transfer_operation_key !== null) {
                $lineageQuery = $lineageQuery->where('transfer_operation_key', (string) $operation->transfer_operation_key);
            } else {
                $lineageQuery = $lineageQuery->whereNull('transfer_operation_key')->orderByDesc('created_at');
            }
            $lineage = $lineageQuery->first();

            $needsRollback = $lineage !== null && (
                in_array((string) $operation->status, ['retryable', 'failed', 'deleting', 'blocked', 'rollback_failed'], true)
                || ((string) $operation->status === 'queued' && (int) $operation->attempts > 0)
            );

            if ($needsRollback) {
                app(RollbackMediaAssetTransfer::class)->execute(
                    (string) $operation->library,
                    (string) $operation->tenant_id,
                    (int) ($operation->owner_user_id ?? $operation->actor_user_id ?? 0),
                    (int) $operation->asset_id,
                    (string) $lineage->destination_library,
                    (int) ($lineage->destination_owner_user_id ?? 0),
                    (int) $lineage->destination_asset_id,
                    (string) $operation->operation_key,
                );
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
                $lineage !== null,
                $operation->transfer_operation_key !== null ? (string) $operation->transfer_operation_key : null,
            );
            $dispatched++;
        } catch (Throwable $exception) {
            $status = DB::table('media_asset_purge_operations')->where('id', $operation->id)->value('status');
            if (! in_array($status, ['rollback_cleanup_pending', 'rollback_cleanup_failed', 'cancelled'], true)) {
                DB::table('media_asset_purge_operations')->where('id', $operation->id)->update([
                    'status' => $lineage !== null ? 'rollback_failed' : 'retryable',
                    'available_at' => $lineage !== null ? now()->addMinutes(15) : now()->addMinute(),
                    'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                    'updated_at' => now(),
                ]);
            }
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

Schedule::command('media:reconcile-transfer-artifacts --age=1800')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('automation:dispatch-due-runs --limit=100')
    ->everyMinute()
    ->withoutOverlapping();
