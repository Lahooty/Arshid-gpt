<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use App\Jobs\PurgeMediaAssetVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class DeleteMediaAssetVersion
{
    /**
     * @return array{status: string, purge_after?: Carbon}
     */
    public function execute(
        string $library,
        string $tenantId,
        int $userId,
        int $assetId,
        int $versionId,
        string $requestId,
    ): array {
        if (! in_array($library, ['site', 'user'], true)) {
            return ['status' => 'asset_missing'];
        }

        $result = DB::transaction(function () use ($library, $tenantId, $userId, $assetId, $versionId, $requestId): array {
            $assetTable = $library === 'site' ? 'site_media_assets' : 'user_media_assets';
            $versionTable = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
            $auditTable = $library === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';

            $assetQuery = DB::table($assetTable)->where('tenant_id', $tenantId)->where('id', $assetId);
            if ($library === 'user') {
                $assetQuery->where('owner_user_id', $userId);
            }
            $asset = $assetQuery->lockForUpdate()->first();
            if ($asset === null || $asset->deleted_at !== null) {
                return ['status' => 'asset_missing'];
            }

            $versionQuery = DB::table($versionTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('id', $versionId)
                ->whereNull('deleted_at');
            if ($library === 'user') {
                $versionQuery->where('owner_user_id', $userId);
            }
            $version = $versionQuery->lockForUpdate()->first();
            if ($version === null) {
                return ['status' => 'version_missing'];
            }

            $disk = Storage::disk((string) $version->storage_disk);
            $path = (string) $version->original_path;
            if (! $disk->exists($path)) {
                return ['status' => 'file_missing'];
            }
            $contents = $disk->get($path);
            if (! hash_equals((string) $version->checksum_sha256, hash('sha256', $contents))) {
                return ['status' => 'checksum_mismatch'];
            }

            $versionsQuery = DB::table($versionTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->whereNull('deleted_at');
            if ($library === 'user') {
                $versionsQuery->where('owner_user_id', $userId);
            }

            $validCount = 0;
            foreach ($versionsQuery->get(['storage_disk', 'original_path', 'checksum_sha256']) as $candidate) {
                $candidateDisk = Storage::disk((string) $candidate->storage_disk);
                $candidatePath = (string) $candidate->original_path;
                if (! $candidateDisk->exists($candidatePath)) {
                    continue;
                }
                if (hash_equals((string) $candidate->checksum_sha256, hash('sha256', $candidateDisk->get($candidatePath)))) {
                    $validCount++;
                }
            }

            if ($validCount <= 1) {
                return ['status' => 'last_valid'];
            }

            $purgeAfter = now()->addDays(30);
            DB::table($versionTable)->where('id', $versionId)->update([
                'deleted_at' => now(),
                'purge_after' => $purgeAfter,
            ]);

            $metadata = json_encode([
                'version_id' => $versionId,
                'version_number' => (int) $version->version_number,
                'checksum_sha256' => (string) $version->checksum_sha256,
                'purge_after' => $purgeAfter->toIso8601String(),
                'retention_days' => 30,
            ], JSON_THROW_ON_ERROR);
            $event = [
                'tenant_id' => $tenantId,
                'actor_user_id' => $userId,
                'asset_id' => $assetId,
                'action' => 'asset.version_delete_scheduled',
                'request_id' => $requestId !== '' ? $requestId : null,
                'metadata' => $metadata,
                'created_at' => now(),
            ];
            if ($library === 'site') {
                $event['folder_id'] = $asset->folder_id;
            } else {
                $event['owner_user_id'] = $userId;
            }
            DB::table($auditTable)->insert($event);

            return ['status' => 'scheduled', 'purge_after' => $purgeAfter];
        });

        if ($result['status'] === 'scheduled' && isset($result['purge_after'])) {
            PurgeMediaAssetVersion::dispatch(
                $library,
                $tenantId,
                $userId,
                $assetId,
                $versionId,
                $requestId !== '' ? $requestId : null,
            )->delay($result['purge_after']);
        }

        return $result;
    }
}
