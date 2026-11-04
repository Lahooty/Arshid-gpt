<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class PurgeMediaAssetVersion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int> */
    public array $backoff = [60, 300, 900];

    public readonly string $library;

    public readonly string $tenantId;

    public readonly int $ownerUserId;

    public readonly int $assetId;

    public readonly int $versionId;

    public readonly ?string $requestId;

    public function __construct(
        string $library,
        string $tenantId,
        int $ownerUserId,
        int $assetId,
        int $versionId,
        ?string $requestId = null,
    ) {
        $this->library = $library;
        $this->tenantId = $tenantId;
        $this->ownerUserId = $ownerUserId;
        $this->assetId = $assetId;
        $this->versionId = $versionId;
        $this->requestId = $requestId;
    }

    public function handle(): void
    {
        if (! in_array($this->library, ['site', 'user'], true)) {
            return;
        }

        DB::transaction(function (): void {
            $assetTable = $this->library === 'site' ? 'site_media_assets' : 'user_media_assets';
            $versionTable = $this->library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
            $auditTable = $this->library === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';

            $assetQuery = DB::table($assetTable)
                ->where('tenant_id', $this->tenantId)
                ->where('id', $this->assetId);

            if ($this->library === 'user') {
                $assetQuery->where('owner_user_id', $this->ownerUserId);
            }
            $asset = $assetQuery->lockForUpdate()->first();
            if ($asset === null || $asset->deleted_at !== null) {
                return;
            }

            $versionQuery = DB::table($versionTable)
                ->where('tenant_id', $this->tenantId)
                ->where('asset_id', $this->assetId)
                ->where('id', $this->versionId)
                ->whereNotNull('deleted_at')
                ->whereNotNull('purge_after');

            if ($this->library === 'user') {
                $versionQuery->where('owner_user_id', $this->ownerUserId);
            }
            $version = $versionQuery->lockForUpdate()->first();
            if ($version === null) {
                return;
            }

            $purgeAfter = Carbon::parse((string) $version->purge_after);
            if (now()->lt($purgeAfter)) {
                self::dispatch(
                    $this->library,
                    $this->tenantId,
                    $this->ownerUserId,
                    $this->assetId,
                    $this->versionId,
                    $this->requestId,
                )->delay($purgeAfter);

                return;
            }

            $activeQuery = DB::table($versionTable)
                ->where('tenant_id', $this->tenantId)
                ->where('asset_id', $this->assetId)
                ->whereNull('deleted_at');

            if ($this->library === 'user') {
                $activeQuery->where('owner_user_id', $this->ownerUserId);
            }

            $validCount = 0;
            foreach ($activeQuery->get(['storage_disk', 'original_path', 'checksum_sha256']) as $candidate) {
                $candidateDisk = Storage::disk((string) $candidate->storage_disk);
                $candidatePath = (string) $candidate->original_path;
                if ($candidateDisk->exists($candidatePath)
                    && hash_equals((string) $candidate->checksum_sha256, hash('sha256', $candidateDisk->get($candidatePath)))) {
                    $validCount++;
                }
            }

            $disk = Storage::disk((string) $version->storage_disk);
            $path = (string) $version->original_path;
            $fileExists = $disk->exists($path);
            $reason = null;

            if ($validCount < 1) {
                $reason = 'last_valid_version_guard';
            } elseif ($fileExists && ! hash_equals(
                (string) $version->checksum_sha256,
                hash('sha256', $disk->get($path)),
            )) {
                $reason = 'version_checksum_mismatch';
            }

            if ($reason !== null) {
                $event = [
                    'tenant_id' => $this->tenantId,
                    'actor_user_id' => $this->ownerUserId,
                    'asset_id' => $this->assetId,
                    'action' => 'asset.version_delete_blocked',
                    'request_id' => $this->requestId,
                    'metadata' => json_encode([
                        'version_id' => $this->versionId,
                        'reason' => $reason,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ];
                if ($this->library === 'site') {
                    $event['folder_id'] = $asset->folder_id;
                } else {
                    $event['owner_user_id'] = $this->ownerUserId;
                }
                DB::table($auditTable)->insert($event);
                Log::warning('Media version purge was blocked.', [
                    'library' => $this->library,
                    'tenant_id' => $this->tenantId,
                    'asset_id' => $this->assetId,
                    'version_id' => $this->versionId,
                    'reason' => $reason,
                ]);

                return;
            }

            // A missing file is treated as an already-completed storage deletion.
            // This makes retries idempotent if the physical delete succeeded but
            // the database transaction or audit insert failed afterward.
            if ($fileExists && ! $disk->delete($path)) {
                throw new \RuntimeException('Media version physical deletion failed.');
            }

            DB::table($versionTable)->where('id', $this->versionId)->delete();
            $event = [
                'tenant_id' => $this->tenantId,
                'actor_user_id' => $this->ownerUserId,
                'asset_id' => $this->assetId,
                'action' => 'asset.version_deleted',
                'request_id' => $this->requestId,
                'metadata' => json_encode([
                    'version_id' => $this->versionId,
                    'version_number' => (int) $version->version_number,
                    'checksum_sha256' => (string) $version->checksum_sha256,
                    'retention_days' => 30,
                    'file_already_missing' => ! $fileExists,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ];
            if ($this->library === 'site') {
                $event['folder_id'] = $asset->folder_id;
            } else {
                $event['owner_user_id'] = $this->ownerUserId;
            }
            DB::table($auditTable)->insert($event);
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Media version purge failed.', [
            'library' => $this->library,
            'tenant_id' => $this->tenantId,
            'asset_id' => $this->assetId,
            'version_id' => $this->versionId,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }
}
