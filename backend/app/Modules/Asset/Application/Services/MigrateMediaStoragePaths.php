<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class MigrateMediaStoragePaths
{
    /** @return array{migrated:int,skipped:int,failed:int,errors:list<array{table:string,id:int,error:string}>} */
    public function migrateAsset(string $library, object $asset, bool $apply, string $targetDisk = 'media_private'): array
    {

        if (! in_array($library, ['site', 'user'], true)) {

            throw new RuntimeException('Unsupported media library.');
        }

        $prefix = $library === 'site' ? 'site_media' : 'user_media';
        $ownerId = $library === 'user' ? (int) $asset->owner_user_id : null;

        if ($library === 'user' && $ownerId < 1) {

            throw new RuntimeException('User media owner is missing.');
        }

        $category = match (true) {
            str_starts_with((string) $asset->mime_type, 'image/') => 'images',
            str_starts_with((string) $asset->mime_type, 'video/') => 'videos',
            str_starts_with((string) $asset->mime_type, 'audio/') => 'audios',
            str_starts_with((string) $asset->mime_type, 'font/') => 'fonts',
            default => 'documents',
        };
        $avatar = $library === 'user' && preg_match('~(?:^|/)avatars(?:/|$)~', (string) $asset->original_path) === 1;
        $records = [[
            'table' => $prefix.'_assets', 'id' => (int) $asset->id,
            'disk' => (string) $asset->storage_disk, 'path' => (string) $asset->original_path,
            'checksum' => $asset->checksum_sha256 ?? null, 'kind' => 'original',
            'date' => $asset->created_at ?? null,
        ]];

        foreach (DB::table($prefix.'_asset_versions')->where('asset_id', $asset->id)->orderBy('id')->get() as $row) {
            $this->assertScope($library, $asset, $row, $ownerId);
            $records[] = [
                'table' => $prefix.'_asset_versions', 'id' => (int) $row->id,
                'disk' => (string) $row->storage_disk, 'path' => (string) $row->original_path,
                'checksum' => $row->checksum_sha256 ?? null, 'kind' => 'versions',
                'date' => $row->created_at ?? null,
            ];
        }

        foreach (DB::table($prefix.'_derivatives')->where('asset_id', $asset->id)->orderBy('id')->get() as $row) {
            $this->assertScope($library, $asset, $row, $ownerId);
            $records[] = [
                'table' => $prefix.'_derivatives', 'id' => (int) $row->id,
                'disk' => (string) $row->storage_disk, 'path' => (string) $row->storage_path,
                'checksum' => $row->checksum_sha256 ?? null, 'kind' => 'derivatives',
                'date' => $row->created_at ?? null,
            ];
        }

        $result = ['migrated' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];

        foreach ($records as $record) {
            $targetCreated = false;
            $target = null;

            try {
                $dateValue = $record['date'] ?? $asset->created_at ?? null;
                $timestamp = $dateValue ? strtotime((string) $dateValue) : false;
                $date = $timestamp === false ? now()->format('Y/m') : date('Y/m', $timestamp);

                if ($library === 'site') {
                    $base = "site-media/{$asset->tenant_id}/{$category}/{$date}";
                } else {
                    $base = "user-media/{$asset->tenant_id}/{$ownerId}/".($avatar ? 'avatars' : $category)."/{$date}";
                }

                $filename = basename($record['path']);

                if ($filename === '' || $filename === '.' || $filename === '/') {

                    throw new RuntimeException('Stored source path has no valid filename.');
                }
                $target = $record['kind'] === 'original'
                    ? "{$base}/{$record['id']}-{$filename}"
                    : "{$base}/{$record['kind']}/{$record['id']}-{$filename}";

                $sourceDisk = Storage::disk($record['disk']);
                $destinationDisk = Storage::disk($targetDisk);

                if (! $sourceDisk->exists($record['path'])) {

                    throw new RuntimeException('Source file is missing.');
                }
                $sourceHash = hash('sha256', $sourceDisk->get($record['path']));

                if (is_string($record['checksum']) && $record['checksum'] !== '' && ! hash_equals($record['checksum'], $sourceHash)) {

                    throw new RuntimeException('Source SHA-256 does not match the database checksum.');
                }

                $canonicalPrefix = $record['kind'] === 'original' ? $base.'/' : $base.'/'.$record['kind'].'/';

                if ($record['disk'] === $targetDisk && str_starts_with($record['path'], $canonicalPrefix)) {
                    $result['skipped']++;

                    continue;
                }

                if (! $apply) {
                    $result['migrated']++;

                    continue;
                }

                if ($destinationDisk->exists($target)) {
                    $targetHash = hash('sha256', $destinationDisk->get($target));

                    if (! hash_equals($sourceHash, $targetHash)) {

                        throw new RuntimeException('Target exists with a different SHA-256.');
                    }
                } else {
                    $stream = $sourceDisk->readStream($record['path']);

                    if (! is_resource($stream)) {

                        throw new RuntimeException('Unable to open source stream.');
                    }

                    try {

                        if (! $destinationDisk->writeStream($target, $stream)) {

                            throw new RuntimeException('Storage copy failed.');
                        }
                    } finally {
                        fclose($stream);
                    }
                    $targetCreated = true;
                    $targetHash = hash('sha256', $destinationDisk->get($target));

                    if (! hash_equals($sourceHash, $targetHash)) {

                        throw new RuntimeException('Target SHA-256 verification failed.');
                    }
                }

                DB::transaction(function () use ($record, $target, $targetDisk, $library, $asset, $prefix, $ownerId, $sourceHash): void {
                    $column = $record['kind'] === 'derivatives' ? 'storage_path' : 'original_path';
                    $query = DB::table($record['table'])->where('id', $record['id'])
                        ->where('tenant_id', $asset->tenant_id)
                        ->where('storage_disk', $record['disk'])
                        ->where($column, $record['path']);

                    if ($library === 'user') {
                        $query->where('owner_user_id', $ownerId);
                    }

                    if ($query->update(['storage_disk' => $targetDisk, $column => $target]) !== 1) {

                        throw new RuntimeException('Database reference changed or disappeared during migration.');
                    }

                    $audit = [
                        'tenant_id' => $asset->tenant_id, 'actor_user_id' => null,
                        'asset_id' => $asset->id, 'action' => 'asset.storage_path_migrated',
                        'request_id' => null,
                        'metadata' => json_encode([
                            'record_table' => $record['table'], 'record_id' => $record['id'],
                            'old_disk' => $record['disk'], 'old_path' => $record['path'],
                            'new_disk' => $targetDisk, 'new_path' => $target, 'sha256' => $sourceHash,
                        ], JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                    ];

                    if ($library === 'user') {
                        $audit['owner_user_id'] = $ownerId;
                    }
                    DB::table($prefix.'_audit_events')->insert($audit);
                });
                $result['migrated']++;
            } catch (Throwable $exception) {

                if ($targetCreated && is_string($target)) {

                    try {
                        Storage::disk($targetDisk)->delete($target);
                    } catch (Throwable) {
                        // The source remains intact; report the original failure.
                    }
                }
                $result['failed']++;
                $result['errors'][] = ['table' => $record['table'], 'id' => $record['id'], 'error' => $exception->getMessage()];
            }
        }

        return $result;
    }

    private function assertScope(string $library, object $asset, object $row, ?int $ownerId): void
    {

        if ((string) $row->tenant_id !== (string) $asset->tenant_id
            || ($library === 'user' && (int) $row->owner_user_id !== $ownerId)) {

            throw new RuntimeException('Related media record crossed its library ownership boundary.');
        }
    }
}
