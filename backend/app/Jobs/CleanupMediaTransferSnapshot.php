<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class CleanupMediaTransferSnapshot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900, 1800, 3600];

    public function __construct(public readonly string $operationKey)
    {
        // The promoted property is the durable identifier for the cleanup manifest.
    }

    public function handle(): void
    {
        $operation = DB::table('media_asset_purge_operations')->where('operation_key', $this->operationKey)->first();
        if ($operation === null || ! in_array((string) $operation->status, ['rollback_cleanup_pending', 'rollback_cleanup_failed'], true)) {
            return;
        }
        $manifest = is_array($operation->path_manifest)
            ? $operation->path_manifest
            : json_decode((string) $operation->path_manifest, true);
        if (! is_array($manifest)) {
            throw new RuntimeException('Transfer rollback cleanup manifest is invalid.');
        }
        foreach ($manifest as $file) {
            if (! is_array($file) || ! isset($file['disk'], $file['path'])) {
                throw new RuntimeException('Transfer rollback cleanup manifest contains an invalid entry.');
            }
            $disk = Storage::disk((string) $file['disk']);
            $path = (string) $file['path'];
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
            if ($disk->exists($path)) {
                throw new RuntimeException('Transfer rollback snapshot cleanup failed.');
            }
        }
        DB::table('media_asset_purge_operations')
            ->where('operation_key', $this->operationKey)
            ->whereIn('status', ['rollback_cleanup_pending', 'rollback_cleanup_failed'])
            ->update([
                'status' => 'cancelled',
                'path_manifest' => json_encode([], JSON_THROW_ON_ERROR),
                'available_at' => null,
                'last_error' => 'Transfer rollback cleanup completed; the prior transfer generation is cancelled.',
                'updated_at' => now(),
            ]);
    }

    public function failed(Throwable $exception): void
    {
        DB::table('media_asset_purge_operations')
            ->where('operation_key', $this->operationKey)
            ->where('status', 'rollback_cleanup_pending')
            ->update([
                'status' => 'rollback_cleanup_failed',
                'available_at' => now()->addMinutes(15),
                'last_error' => mb_substr($exception->getMessage(), 0, 4000),
                'updated_at' => now(),
            ]);
    }
}
