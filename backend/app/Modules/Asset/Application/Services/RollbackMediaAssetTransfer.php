<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use App\Jobs\CleanupMediaTransferSnapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use RuntimeException;

final class RollbackMediaAssetTransfer
{
    public function execute(
        string $sourceLibrary,
        string $tenantId,
        int $sourceOwnerId,
        int $sourceAssetId,
        string $destinationLibrary,
        int $destinationOwnerId,
        int $destinationAssetId,
        string $purgeOperationKey,
        ?string $requestId,
    ): void {
        if (! in_array($sourceLibrary, ['site', 'user'], true)
            || ! in_array($destinationLibrary, ['site', 'user'], true)
            || $sourceLibrary === $destinationLibrary) {
            throw new RuntimeException('Invalid media transfer rollback scope.');
        }

        $source = $this->asset($sourceLibrary, $tenantId, $sourceOwnerId, $sourceAssetId, true);
        $destination = $this->asset($destinationLibrary, $tenantId, $destinationOwnerId, $destinationAssetId, false);
        if ($source === null || $destination === null) {
            throw new RuntimeException('The source or staged destination is missing; transfer rollback is blocked.');
        }

        $this->restoreFile((string) $source->storage_disk, (string) $source->original_path, (string) $destination->storage_disk, (string) $destination->original_path, (string) $source->checksum_sha256);

        $sourceVersions = $this->versions($sourceLibrary, $tenantId, $sourceOwnerId, $sourceAssetId);
        $destinationVersions = $this->versions($destinationLibrary, $tenantId, $destinationOwnerId, $destinationAssetId);
        if ($sourceVersions->count() !== $destinationVersions->count()) {
            throw new RuntimeException('Transfer snapshot version inventory does not match the source.');
        }
        foreach ($sourceVersions as $sourceVersion) {
            $destinationVersion = $destinationVersions->firstWhere('version_number', $sourceVersion->version_number);
            if ($destinationVersion === null) {
                throw new RuntimeException('A source media version is missing from the transfer snapshot.');
            }
            $this->restoreFile((string) $sourceVersion->storage_disk, (string) $sourceVersion->original_path, (string) $destinationVersion->storage_disk, (string) $destinationVersion->original_path, (string) $sourceVersion->checksum_sha256);
        }

        $sourceDerivatives = $this->derivatives($sourceLibrary, $tenantId, $sourceOwnerId, $sourceAssetId);
        $destinationDerivatives = $this->derivatives($destinationLibrary, $tenantId, $destinationOwnerId, $destinationAssetId);
        if ($sourceDerivatives->count() !== $destinationDerivatives->count()) {
            throw new RuntimeException('Transfer snapshot derivative inventory does not match the source.');
        }
        foreach ($sourceDerivatives as $index => $sourceDerivative) {
            $destinationDerivative = $destinationDerivatives->values()->get($index);
            if ($destinationDerivative === null || $destinationDerivative->variant !== $sourceDerivative->variant) {
                throw new RuntimeException('A source media derivative is missing or mismatched in the transfer snapshot.');
            }
            $checksum = (string) ($sourceDerivative->checksum_sha256 ?: $destinationDerivative->checksum_sha256);
            if ($checksum === '' || ($destinationDerivative->checksum_sha256 !== null && ! hash_equals($checksum, (string) $destinationDerivative->checksum_sha256))) {
                throw new RuntimeException('Transfer snapshot derivative checksum metadata does not match the source.');
            }
            $this->restoreFile((string) $sourceDerivative->storage_disk, (string) $sourceDerivative->storage_path, (string) $destinationDerivative->storage_disk, (string) $destinationDerivative->storage_path, $checksum);
        }

        if ($source->trashed()) {
            $source->restore();
        }

        $snapshotPaths = $this->snapshotPaths($destinationLibrary, $tenantId, $destinationOwnerId, $destinationAssetId, $destination);
        DB::transaction(function () use ($sourceLibrary, $tenantId, $sourceOwnerId, $sourceAssetId, $destinationLibrary, $destinationOwnerId, $destinationAssetId, $purgeOperationKey, $snapshotPaths, $requestId): void {
            $source = $this->asset($sourceLibrary, $tenantId, $sourceOwnerId, $sourceAssetId, true);
            $destination = $this->asset($destinationLibrary, $tenantId, $destinationOwnerId, $destinationAssetId, true);
            if ($source === null || $destination === null) {
                throw new RuntimeException('Transfer rollback records changed before commit.');
            }
            if ($source->trashed()) {
                $source->restore();
            }

            $sourceAuditTable = $sourceLibrary === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';
            $destinationAuditTable = $destinationLibrary === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';
            $sourceStagedAction = $sourceLibrary === 'site' ? 'asset.transfer_staged_to_user_media' : 'asset.transfer_staged_to_site_media';
            $destinationStagedAction = $sourceLibrary === 'site' ? 'asset.transfer_staged_from_site_media' : 'asset.transfer_staged_from_user_media';
            $sourceAudit = DB::table($sourceAuditTable)->where('tenant_id', $tenantId)->where('asset_id', $sourceAssetId)->where('action', $sourceStagedAction);
            $destinationAudit = DB::table($destinationAuditTable)->where('tenant_id', $tenantId)->where('asset_id', $destinationAssetId)->where('action', $destinationStagedAction);
            if ($requestId === null) {
                $sourceAudit->whereNull('request_id');
                $destinationAudit->whereNull('request_id');
            } else {
                $sourceAudit->where('request_id', $requestId);
                $destinationAudit->where('request_id', $requestId);
            }
            $sourceAudit->update(['action' => 'asset.transfer_rolled_back']);
            $destinationAudit->update(['action' => 'asset.transfer_rolled_back']);

            DB::table('media_asset_transfer_lineages')
                ->where('tenant_id', $tenantId)
                ->where('source_library', $sourceLibrary)
                ->where('source_asset_id', $sourceAssetId)
                ->where('destination_library', $destinationLibrary)
                ->where('destination_asset_id', $destinationAssetId)
                ->where('operation', 'move')
                ->update(['operation' => 'rolled_back', 'updated_at' => now()]);

            $destination->forceDelete();

            DB::table('media_asset_purge_operations')
                ->where('operation_key', $purgeOperationKey)
                ->update([
                    'status' => 'rollback_cleanup_pending',
                    'path_manifest' => json_encode($snapshotPaths, JSON_THROW_ON_ERROR),
                    'available_at' => now(),
                    'last_error' => 'Source restored; staged destination storage cleanup is pending.',
                    'updated_at' => now(),
                ]);
        });

        try {
            foreach ($snapshotPaths as $file) {
                $disk = Storage::disk($file['disk']);
                if ($disk->exists($file['path'])) {
                    $disk->delete($file['path']);
                }
                if ($disk->exists($file['path'])) {
                    throw new RuntimeException('Staged transfer snapshot cleanup failed.');
                }
            }
            DB::table('media_asset_purge_operations')
                ->where('operation_key', $purgeOperationKey)
                ->update([
                    'status' => 'cancelled',
                    'path_manifest' => json_encode([], JSON_THROW_ON_ERROR),
                    'available_at' => null,
                    'last_error' => 'Transfer was rolled back; a new request must create a new operation generation.',
                    'updated_at' => now(),
                ]);
        } catch (\Throwable $exception) {
            CleanupMediaTransferSnapshot::dispatch($purgeOperationKey);
            throw new RuntimeException('Source was restored, but staged snapshot cleanup is pending recovery.', 0, $exception);
        }
    }

    private function asset(string $library, string $tenantId, int $ownerId, int $assetId, bool $withTrashed): SiteMediaAsset|UserMediaAsset|null
    {
        if ($library === 'site') {
            $query = $withTrashed ? SiteMediaAsset::withTrashed() : SiteMediaAsset::query();

            return $query->where('tenant_id', $tenantId)->find($assetId);
        }
        $query = $withTrashed ? UserMediaAsset::withTrashed() : UserMediaAsset::query();

        return $query->where('tenant_id', $tenantId)->where('owner_user_id', $ownerId)->find($assetId);
    }

    /** @return Collection<int, \stdClass> */
    private function versions(string $library, string $tenantId, int $ownerId, int $assetId): Collection
    {
        $table = $library === 'site' ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId);
        if ($library === 'user') {
            $query->where('owner_user_id', $ownerId);
        }

        return $query->orderBy('version_number')->get();
    }

    /** @return Collection<int, \stdClass> */
    private function derivatives(string $library, string $tenantId, int $ownerId, int $assetId): Collection
    {
        $table = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId);
        if ($library === 'user') {
            $query->where('owner_user_id', $ownerId);
        }

        return $query->orderBy('id')->get();
    }

    /** @return array<int, array{disk: string, path: string}> */
    private function snapshotPaths(string $library, string $tenantId, int $ownerId, int $assetId, SiteMediaAsset|UserMediaAsset $asset): array
    {
        $paths = [['disk' => (string) $asset->storage_disk, 'path' => (string) $asset->original_path]];
        foreach ($this->versions($library, $tenantId, $ownerId, $assetId) as $version) {
            $paths[] = ['disk' => (string) $version->storage_disk, 'path' => (string) $version->original_path];
        }
        foreach ($this->derivatives($library, $tenantId, $ownerId, $assetId) as $derivative) {
            $paths[] = ['disk' => (string) $derivative->storage_disk, 'path' => (string) $derivative->storage_path];
        }

        return $paths;
    }

    private function restoreFile(string $sourceDiskName, string $sourcePath, string $snapshotDiskName, string $snapshotPath, string $checksum): void
    {
        $snapshotDisk = Storage::disk($snapshotDiskName);
        if (! $snapshotDisk->exists($snapshotPath)) {
            throw new RuntimeException('A required transfer snapshot file is missing.');
        }
        $contents = $snapshotDisk->get($snapshotPath);
        if ($checksum === '' || ! hash_equals($checksum, hash('sha256', $contents))) {
            throw new RuntimeException('Transfer snapshot checksum verification failed.');
        }
        $sourceDisk = Storage::disk($sourceDiskName);
        if (! $sourceDisk->put($sourcePath, $contents)) {
            throw new RuntimeException('The original media file could not be restored from its snapshot.');
        }
        if (! $sourceDisk->exists($sourcePath) || ! hash_equals($checksum, hash('sha256', (string) $sourceDisk->get($sourcePath)))) {
            throw new RuntimeException('Restored original media failed checksum verification.');
        }
    }
}
