<?php

declare(strict_types=1);

namespace Modules\\Asset\\Application\\Services;

use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Storage;
use RuntimeException;
use Throwable;

final class CleanupMigratedMediaStorageSources
{
    private const REFERENCES = [
        'site_media_assets' => 'original_path',
        'site_media_asset_versions' => 'original_path',
        'site_media_derivatives' => 'storage_path',
        'user_media_assets' => 'original_path',
        'user_media_asset_versions' => 'original_path',
        'user_media_derivatives' => 'storage_path',
    ];

    /**
     * Delete only source objects recorded by a successful migration, after the
     * destination checksum and the absence of every database reference are verified.
     *
     * @return array{eligible:int,deleted:int,skipped:int,failed:int,errors:list<array{audit_id:int,error:string}>}
     */
    public function cleanup(string $library, bool $apply, int $batch = 100): array
    {
        if (! in_array($library, ['site', 'user'], true) || $batch < 1 || $batch > 1000) {
            throw new RuntimeException('Invalid media source cleanup scope or batch size.');
        }

        $auditTable = $library.'_media_audit_events';
        $result = ['eligible' => 0, 'deleted' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];

        DB::table($auditTable)
            ->where('action', 'asset.storage_path_migrated')
            ->orderBy('id')
            ->chunkById($batch, function ($events) use ($library, $auditTable, $apply, &$result): void {
                foreach ($events as $event) {
                    try {
                        $metadata = is_array($event->metadata)
                            ? $event->metadata
                            : json_decode((string) $event->metadata, true, 512, JSON_THROW_ON_ERROR);

                        if (! is_array($metadata)) {
                            throw new RuntimeException('Migration audit metadata is invalid.');
                        }

                        $table = $metadata['record_table'] ?? null;
                        $recordId = filter_var($metadata['record_id'] ?? null, FILTER_VALIDATE_INT);
                        $oldDisk = $metadata['old_disk'] ?? null;
                        $oldPath = $metadata['old_path'] ?? null;
                        $newDisk = $metadata['new_disk'] ?? null;
                        $newPath = $metadata['new_path'] ?? null;
                        $expectedHash = $metadata['sha256'] ?? null;
                        $allowedTables = $library === 'site'
                            ? ['site_media_assets', 'site_media_asset_versions', 'site_media_derivatives']
                            : ['user_media_assets', 'user_media_asset_versions', 'user_media_derivatives'];

                        if (! in_array($table, $allowedTables, true)
                            || ! is_int($recordId) || $recordId < 1
                            || ! is_string($oldDisk) || $oldDisk === ''
                            || ! is_string($oldPath) || $oldPath === ''
                            || ! is_string($newDisk) || $newDisk === ''
                            || ! is_string($newPath) || $newPath === ''
                            || ! is_string($expectedHash) || preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1) {
                            throw new RuntimeException('Migration audit record is missing validated source or destination data.');
                        }

                        if ($oldDisk === $newDisk && $oldPath === $newPath) {
                            $result['skipped']++;

                            continue;
                        }

                        if ($this->hasDatabaseReference($oldDisk, $oldPath)) {
                            $result['skipped']++;

                            continue;
                        }

                        $source = Storage::disk($oldDisk);
                        $destination = Storage::disk($newDisk);

                        if (! $source->exists($oldPath)) {
                            $result['skipped']++;

                            continue;
                        }

                        if (! $destination->exists($newPath)) {
                            throw new RuntimeException('Verified destination file is missing; source was retained.');
                        }

                        $sourceHash = hash('sha256', $source->get($oldPath));
                        $destinationHash = hash('sha256', $destination->get($newPath));

                        if (! hash_equals($expectedHash, $sourceHash)
                            || ! hash_equals($expectedHash, $destinationHash)) {
                            throw new RuntimeException('Source or destination checksum differs from the migration audit; source was retained.');
                        }

                        $result['eligible']++;

                        if (! $apply) {
                            continue;
                        }

                        // Recheck references immediately before deletion. Production execution
                        // must also run in maintenance/read-only mode to prevent concurrent writes.
                        if ($this->hasDatabaseReference($oldDisk, $oldPath)) {
                            $result['eligible']--;
                            $result['skipped']++;

                            continue;
                        }

                        if (! $source->delete($oldPath) || $source->exists($oldPath)) {
                            throw new RuntimeException('Storage did not confirm source deletion.');
                        }

                        $audit = [
                            'tenant_id' => $event->tenant_id,
                            'actor_user_id' => null,
                            'asset_id' => $event->asset_id,
                            'action' => 'asset.storage_source_cleaned',
                            'request_id' => null,
                            'metadata' => json_encode([
                                'migration_audit_id' => (int) $event->id,
                                'record_table' => $table,
                                'record_id' => $recordId,
                                'old_disk' => $oldDisk,
                                'old_path' => $oldPath,
                                'new_disk' => $newDisk,
                                'new_path' => $newPath,
                                'sha256' => $expectedHash,
                            ], JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                        ];

                        if ($library === 'user') {
                            $audit['owner_user_id'] = $event->owner_user_id;
                        }

                        DB::table($auditTable)->insert($audit);
                        $result['deleted']++;
                    } catch (Throwable $exception) {
                        $result['failed']++;
                        $result['errors'][] = ['audit_id' => (int) $event->id, 'error' => $exception->getMessage()];
                    }
                }
            }, 'id');

        return $result;
    }

    private function hasDatabaseReference(string $disk, string $path): bool
    {
        foreach (self::REFERENCES as $table => $column) {
            if (DB::table($table)->where('storage_disk', $disk)->where($column, $path)->exists()) {
                return true;
            }
        }

        return false;
    }
}
