<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Durable storage-side journal for files created before the transfer DB transaction commits.
 *
 * The journal is written before each destination object. A stale journal with no committed
 * lineage is safe to clean; a committed lineage means the destination owns those objects.
 */
final class MediaTransferArtifactManifest
{
    private const DISK = 'media_private';

    private const DIRECTORY = 'media-transfer-manifests';

    /** @param array<string, mixed> $context */
    public function begin(string $operationKey, array $context): void
    {
        $manifest = [
            ...$context,
            'operation_key' => $operationKey,
            'status' => 'staging',
            'paths' => [],
            'updated_at' => now()->toIso8601String(),
        ];
        $this->write($operationKey, $manifest);
        DB::table('media_asset_transfer_operation_leases')->updateOrInsert(
            ['operation_key' => $operationKey],
            ['heartbeat_at' => now(), 'lease_expires_at' => now()->addHours(6), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function recordPath(string $operationKey, string $disk, string $path): void
    {
        $manifest = $this->read($operationKey);
        $key = $disk.'|'.$path;
        $manifest['paths'][$key] = ['disk' => $disk, 'path' => $path];
        $manifest['updated_at'] = now()->toIso8601String();
        $this->write($operationKey, $manifest);
        DB::table('media_asset_transfer_operation_leases')->where('operation_key', $operationKey)->update([
            'heartbeat_at' => now(), 'lease_expires_at' => now()->addHours(6), 'updated_at' => now(),
        ]);
    }

    public function complete(string $operationKey): void
    {
        $disk = Storage::disk(self::DISK);
        $path = $this->path($operationKey);
        try {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
            if ($disk->exists($path)) {
                throw new RuntimeException('Completed media transfer journal could not be removed.');
            }
        } catch (Throwable $exception) {
            // The reconciler will recognize the committed lineage and remove this journal.
            Log::warning('Completed media transfer journal cleanup is deferred.', [
                'operation_key' => $operationKey,
                'exception' => $exception::class,
            ]);
        }
        DB::table('media_asset_transfer_operation_leases')->where('operation_key', $operationKey)->delete();
    }

    public function cleanup(string $operationKey): void
    {
        $journalPath = $this->path($operationKey);
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($journalPath)) {
            return;
        }

        $manifest = $this->read($operationKey);
        foreach ($manifest['paths'] as $file) {
            if (! is_array($file) || ! isset($file['disk'], $file['path'])) {
                throw new RuntimeException('Media transfer artifact journal contains an invalid path.');
            }
            $target = Storage::disk((string) $file['disk']);
            $targetPath = (string) $file['path'];
            if ($target->exists($targetPath)) {
                $target->delete($targetPath);
            }
            if ($target->exists($targetPath)) {
                throw new RuntimeException('A partially written media transfer artifact could not be removed.');
            }
        }

        if (! $disk->delete($journalPath)) {
            throw new RuntimeException('Media transfer artifact journal could not be removed after cleanup.');
        }
        DB::table('media_asset_transfer_operation_leases')->where('operation_key', $operationKey)->delete();
    }

    public function reconcileStale(int $olderThanSeconds = 1800): int
    {
        $disk = Storage::disk(self::DISK);
        $cutoff = now()->subSeconds(max(0, $olderThanSeconds))->timestamp;
        $reconciled = 0;

        foreach ($disk->allFiles(self::DIRECTORY) as $path) {
            try {
                if ($disk->lastModified($path) > $cutoff) {
                    continue;
                }
                $operationKeyFromPath = basename($path, '.json');
                if (DB::table('media_asset_transfer_operation_leases')
                    ->where('operation_key', $operationKeyFromPath)
                    ->where('lease_expires_at', '>', now())
                    ->exists()) {
                    continue;
                }

                $contents = $disk->get($path);
                $manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($manifest) || ! isset(
                    $manifest['operation_key'],
                    $manifest['tenant_id'],
                    $manifest['source_library'],
                    $manifest['source_asset_id'],
                    $manifest['destination_library'],
                )) {
                    throw new RuntimeException('Stale media transfer journal is invalid.');
                }

                $committed = DB::table('media_asset_transfer_lineages')
                    ->where('transfer_operation_key', (string) $manifest['operation_key'])
                    ->where('tenant_id', (string) $manifest['tenant_id'])
                    ->where('source_library', (string) $manifest['source_library'])
                    ->where('source_asset_id', (int) $manifest['source_asset_id'])
                    ->where('destination_library', (string) $manifest['destination_library'])
                    ->exists();

                if (! $committed) {
                    // Legacy moves used the same key for transfer and purge; trust only a completed ledger.
                    $legacyCompleted = DB::table('media_asset_purge_operations')
                        ->where('operation_key', (string) $manifest['operation_key'])
                        ->where('tenant_id', (string) $manifest['tenant_id'])
                        ->where('library', (string) $manifest['source_library'])
                        ->where('asset_id', (int) $manifest['source_asset_id'])
                        ->where('status', 'completed')
                        ->exists();
                    $committed = $legacyCompleted && DB::table('media_asset_transfer_lineages')
                        ->whereNull('transfer_operation_key')
                        ->where('tenant_id', (string) $manifest['tenant_id'])
                        ->where('source_library', (string) $manifest['source_library'])
                        ->where('source_asset_id', (int) $manifest['source_asset_id'])
                        ->where('destination_library', (string) $manifest['destination_library'])
                        ->exists();
                }
                if ($committed) {
                    $disk->delete($path);
                    DB::table('media_asset_transfer_operation_leases')->where('operation_key', (string) $manifest['operation_key'])->delete();
                    if ($disk->exists($path)) {
                        throw new RuntimeException('Committed media transfer journal could not be removed.');
                    }
                } else {
                    $this->cleanup((string) $manifest['operation_key']);
                }
                $reconciled++;
            } catch (Throwable $exception) {
                Log::critical('Stale media transfer journal reconciliation failed.', [
                    'path' => $path,
                    'exception' => $exception::class,
                ]);
            }
        }

        return $reconciled;
    }

    /** @return array<string, mixed> */
    private function read(string $operationKey): array
    {
        $path = $this->path($operationKey);
        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($path)) {
            throw new RuntimeException('Media transfer artifact journal is missing.');
        }

        $manifest = json_decode($disk->get($path), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($manifest) || ! is_array($manifest['paths'] ?? null)) {
            throw new RuntimeException('Media transfer artifact journal is invalid.');
        }

        return $manifest;
    }

    /** @param array<string, mixed> $manifest */
    private function write(string $operationKey, array $manifest): void
    {
        $path = $this->path($operationKey);
        $disk = Storage::disk(self::DISK);
        if (! $disk->put($path, json_encode($manifest, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Media transfer artifact journal could not be persisted.');
        }
        if (! $disk->exists($path)) {
            throw new RuntimeException('Media transfer artifact journal write could not be verified.');
        }
    }

    private function path(string $operationKey): string
    {
        if (preg_match('/^[a-f0-9-]{36}$/iD', $operationKey) !== 1) {
            throw new RuntimeException('Invalid media transfer operation key.');
        }

        return self::DIRECTORY.'/'.$operationKey.'.json';
    }
}
