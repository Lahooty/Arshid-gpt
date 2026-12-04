<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use App\Infrastructure\EventBus\EventBus;
use App\Jobs\PurgeMediaAsset;
use DomainException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Integration\Events\UserMediaAssetTransferredToSite;
use RuntimeException;
use Throwable;

final class TransferUserMediaAssetToSite
{
    /**
     * @return array{asset: SiteMediaAsset, operation: string, usage_count: int, original_owner_user_id: ?int}
     */
    public function execute(
        string $tenantId,
        int $actorId,
        int $sourceOwnerId,
        int $assetId,
        ?int $destinationFolderId,
        string $requestedOperation,
        ?string $requestId,
        bool $publishOwnerNotification = true,
    ): array {
        if (! in_array($requestedOperation, ['copy', 'move'], true)) {
            throw new DomainException('Unsupported media transfer operation.');
        }

        $storedPaths = [];
        $transferOperationKey = (string) Str::uuid();
        $purgeOperationKey = (string) Str::uuid();
        $artifactManifest = app(MediaTransferArtifactManifest::class);

        try {
            $artifactManifest->begin($transferOperationKey, [
                'tenant_id' => $tenantId,
                'source_library' => 'user',
                'source_asset_id' => $assetId,
                'destination_library' => 'site',
                'operation' => $requestedOperation,
            ]);
            $result = DB::transaction(function () use (
                $tenantId,
                $actorId,
                $sourceOwnerId,
                $assetId,
                $destinationFolderId,
                $requestedOperation,
                $requestId,
                $publishOwnerNotification,
                $purgeOperationKey,
                $transferOperationKey,
                &$storedPaths,
            ): array {
                $source = UserMediaAsset::query()
                    ->where('tenant_id', $tenantId)
                    ->where('owner_user_id', $sourceOwnerId)
                    ->lockForUpdate()
                    ->find($assetId);

                if ($source === null) {
                    throw new DomainException('Source user media asset was not found.');
                }

                DB::table('users')->where('id', $sourceOwnerId)->lockForUpdate()->first();
                if (! DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $sourceOwnerId)->where('status', 'active')->exists()) {
                    throw new DomainException('Source media owner is not an active member of this tenant.');
                }

                $sourceMetadata = is_array($source->metadata) ? $source->metadata : [];
                $sourceOrigin = is_array($sourceMetadata['transferred_from'] ?? null)
                    ? $sourceMetadata['transferred_from']
                    : [];

                // The persisted lineage is authoritative for both provenance and original ownership.
                $sourceLineage = DB::table('media_asset_transfer_lineages')
                    ->where('tenant_id', $tenantId)
                    ->where('destination_library', 'user')
                    ->where('destination_asset_id', $assetId)
                    ->lockForUpdate()
                    ->first();

                if ($sourceLineage !== null) {
                    if ($sourceLineage->source_library !== 'site'
                        || ($sourceLineage->destination_owner_user_id !== null
                            && (int) $sourceLineage->destination_owner_user_id !== $sourceOwnerId)) {
                        throw new DomainException('The User Media asset has an invalid or mismatched transfer lineage.');
                    }

                    $lineageId = (string) $sourceLineage->lineage_id;
                    $originalOwnerId = $sourceLineage->original_owner_user_id !== null
                        ? (int) $sourceLineage->original_owner_user_id
                        : $sourceOwnerId;

                    if ($originalOwnerId !== $sourceOwnerId) {
                        throw new DomainException('A Site-origin User asset can only be transferred by its verified original owner.');
                    }

                    $originalSiteAsset = SiteMediaAsset::withTrashed()
                        ->where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->find((int) $sourceLineage->source_asset_id);

                    if ($originalSiteAsset !== null) {
                        throw new DomainException('The original Site Media asset still exists; transferring this returned copy would create a duplicate.');
                    }
                } else {
                    if (isset($sourceMetadata['transfer_lineage_id']) || isset($sourceOrigin['library'])) {
                        throw new DomainException('The claimed Site Media origin has no verifiable lineage; transfer is blocked.');
                    }

                    $lineageId = hash('sha256', $tenantId.'|user|'.$source->id);
                    $originalOwnerId = $sourceOwnerId;
                }

                if ($destinationFolderId !== null) {
                    $folder = SiteMediaFolder::query()
                        ->where('tenant_id', $tenantId)
                        ->lockForUpdate()
                        ->find($destinationFolderId);

                    if ($folder === null) {
                        throw new DomainException('Destination site media folder was not found.');
                    }
                }

                $usageCount = (int) DB::table('users')
                    ->where('id', $sourceOwnerId)
                    ->where('avatar_asset_id', $assetId)
                    ->count();

                if (DB::getSchemaBuilder()->hasTable('user_media_watermark_presets')) {
                    $lockedWatermarkPresets = DB::table('user_media_watermark_presets')
                        ->where('tenant_id', $tenantId)
                        ->where('owner_user_id', $sourceOwnerId)
                        ->where('logo_asset_id', $assetId)
                        ->lockForUpdate()
                        ->get(['id']);

                    $usageCount += $lockedWatermarkPresets->count();
                }

                $existingLineage = DB::table('media_asset_transfer_lineages')
                    ->where('tenant_id', $tenantId)
                    ->where('lineage_id', $lineageId)
                    ->where('destination_library', 'site')
                    ->where('source_library', 'user')
                    ->where('source_asset_id', $assetId)
                    ->lockForUpdate()
                    ->first();

                if ($existingLineage !== null) {
                    if ($existingLineage->source_library === 'user'
                        && (int) $existingLineage->source_asset_id === $assetId
                        && $existingLineage->operation === $requestedOperation) {
                        $existingDestination = SiteMediaAsset::query()
                            ->where('tenant_id', $tenantId)
                            ->find((int) $existingLineage->destination_asset_id);
                        if ($existingDestination !== null) {
                            return [
                                'asset' => $existingDestination,
                                'operation' => $requestedOperation,
                                'usage_count' => $usageCount,
                                'original_owner_user_id' => $originalOwnerId,
                            ];
                        }
                    }

                    throw new DomainException('This media lineage already exists in Site Media Library.');
                }

                if ($requestedOperation === 'move') {
                    app(MediaAssetTransferPolicy::class)->assertMoveAllowed($usageCount);
                }

                $sourceDisk = Storage::disk((string) $source->storage_disk);
                $destinationDisk = Storage::disk('media_private');
                $contents = $sourceDisk->get((string) $source->original_path);
                $sourceChecksum = (string) $source->checksum_sha256;

                if ($sourceChecksum === '' || ! hash_equals($sourceChecksum, hash('sha256', $contents))) {
                    throw new RuntimeException('Source media checksum verification failed.');
                }

                $destinationPath = $this->copyToPrivateStorage($destinationDisk, $contents, $tenantId, $storedPaths, $transferOperationKey);
                $metadata = is_array($source->metadata) ? $source->metadata : [];
                unset($metadata['robots'], $metadata['transferred_from']);
                $metadata['transfer_lineage_id'] = $lineageId;
                if ($requestedOperation === 'move') {
                    // Stage the destination until source hard deletion commits.
                    $metadata['transfer_pending_original_status'] = (string) $source->processing_status;
                }
                $metadata['transferred_from'] = [
                    'library' => 'user',
                    'asset_id' => (int) $source->id,
                    'owner_user_id' => $sourceOwnerId,
                    'original_owner_user_id' => $originalOwnerId,
                    'operation_actor_user_id' => $actorId,
                    'operation' => $requestedOperation,
                ];

                $destination = SiteMediaAsset::query()->create([
                    'tenant_id' => $tenantId,
                    'folder_id' => $destinationFolderId,
                    'uploaded_by_user_id' => $actorId,
                    'original_name' => $source->original_name,
                    'mime_type' => $source->mime_type,
                    'extension' => $source->extension,
                    'byte_size' => $source->byte_size,
                    'checksum_sha256' => $sourceChecksum,
                    'width' => $source->width,
                    'height' => $source->height,
                    'storage_disk' => 'media_private',
                    'original_path' => $destinationPath,
                    'processing_status' => $requestedOperation === 'move' ? 'transfer_pending' : $source->processing_status,
                    'metadata' => $metadata,
                ]);

                DB::table('media_asset_transfer_lineages')->insert([
                    'tenant_id' => $tenantId,
                    'lineage_id' => $lineageId,
                    'source_library' => 'user',
                    'source_asset_id' => $assetId,
                    'source_owner_user_id' => $sourceOwnerId,
                    'destination_library' => 'site',
                    'destination_asset_id' => (int) $destination->id,
                    'destination_owner_user_id' => null,
                    'original_owner_user_id' => (int) ($originalOwnerId),
                    'operation_actor_user_id' => $actorId,
                    'operation' => $requestedOperation,
                    'transfer_operation_key' => $transferOperationKey,
                    'request_id' => $requestId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->copyVersionsAndDerivatives(
                    $tenantId,
                    $sourceOwnerId,
                    $actorId,
                    (int) $source->id,
                    (int) $destination->id,
                    $destinationDisk,
                    $storedPaths,
                    $transferOperationKey,
                );

                DB::table('user_media_audit_events')->insert([
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $actorId,
                    'owner_user_id' => $sourceOwnerId,
                    'asset_id' => $assetId,
                    'action' => $requestedOperation === 'move' ? 'asset.transfer_staged_to_site_media' : 'asset.transferred_to_site_media',
                    'request_id' => $requestId,
                    'metadata' => json_encode([
                        'operation' => $requestedOperation,
                        'destination_asset_id' => (int) $destination->id,
                        'source_asset_id' => $assetId,
                        'source_owner_user_id' => $sourceOwnerId,
                        'original_owner_user_id' => $originalOwnerId,
                        'operation_actor_user_id' => $actorId,
                        'usage_count' => $usageCount,
                        'checksum_sha256' => $sourceChecksum,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                DB::table('site_media_audit_events')->insert([
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $actorId,
                    'asset_id' => (int) $destination->id,
                    'action' => $requestedOperation === 'move' ? 'asset.transfer_staged_from_user_media' : 'asset.received_from_user_media',
                    'request_id' => $requestId,
                    'metadata' => json_encode([
                        'operation' => $requestedOperation,
                        'source_asset_id' => $assetId,
                        'source_owner_user_id' => $sourceOwnerId,
                        'original_owner_user_id' => $originalOwnerId,
                        'operation_actor_user_id' => $actorId,
                        'source_library' => 'user',
                        'checksum_sha256' => $sourceChecksum,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                if ($publishOwnerNotification && $requestedOperation === 'copy') {
                    app(EventBus::class)->publish(new UserMediaAssetTransferredToSite(
                        sourceAssetId: $assetId,
                        destinationAssetId: (int) $destination->id,
                        originalOwnerUserId: $originalOwnerId,
                        operationActorUserId: $actorId,
                        operation: $requestedOperation,
                        requestId: $requestId,
                        occurredAt: now()->toDateTimeImmutable(),
                    ), $tenantId);
                }

                if ($requestedOperation === 'move') {
                    $this->markSourceForPermanentPurge($source);
                    DB::table('media_asset_purge_operations')->insertOrIgnore([
                        'id' => (string) Str::uuid(),
                        'operation_key' => $purgeOperationKey,
                        'transfer_operation_key' => $transferOperationKey,
                        'library' => 'user',
                        'tenant_id' => $tenantId,
                        'owner_user_id' => $sourceOwnerId,
                        'asset_id' => $assetId,
                        'request_id' => $requestId,
                        'actor_user_id' => $actorId,
                        'bypass_retention' => true,
                        'status' => 'pending',
                        'path_manifest' => json_encode([], JSON_THROW_ON_ERROR),
                        'deleted_paths' => json_encode([], JSON_THROW_ON_ERROR),
                        'attempts' => 0,
                        'available_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                return [
                    'asset' => $destination->refresh(),
                    'operation' => $requestedOperation,
                    'usage_count' => $usageCount,
                    'original_owner_user_id' => $originalOwnerId,
                ];
            }, 1);
        } catch (Throwable $exception) {
            try {
                $artifactManifest->cleanup($transferOperationKey);
            } catch (Throwable $cleanupException) {
                Log::critical('Transfer artifact journal cleanup failed; scheduled reconciliation is required.', [
                    'tenant_id' => $tenantId,
                    'request_id' => $requestId,
                    'operation_key' => $transferOperationKey,
                    'exception' => $cleanupException::class,
                ]);
            }

            throw $exception;
        }

        if ($requestedOperation === 'move') {
            try {
                PurgeMediaAsset::dispatchSync(
                    'user', $tenantId, $sourceOwnerId, $assetId, $requestId, $actorId, true, $purgeOperationKey, true, $transferOperationKey,
                );
            } catch (Throwable $exception) {
                try {
                    app(RollbackMediaAssetTransfer::class)->execute(
                        'user', $tenantId, $sourceOwnerId, $assetId, 'site', 0, (int) $result['asset']->id, $purgeOperationKey,
                    );
                } catch (Throwable $rollbackException) {
                    DB::table('media_asset_purge_operations')
                        ->where('operation_key', $purgeOperationKey)
                        ->whereNotIn('status', ['rollback_cleanup_pending', 'rollback_cleanup_failed', 'cancelled'])
                        ->update([
                            'status' => 'rollback_failed',
                            'available_at' => now()->addMinutes(15),
                            'last_error' => mb_substr($rollbackException->getMessage(), 0, 4000),
                            'updated_at' => now(),
                        ]);
                    Log::critical('Media transfer rollback could not be completed; the destination snapshot was retained.', [
                        'tenant_id' => $tenantId,
                        'source_asset_id' => $assetId,
                        'destination_asset_id' => (int) $result['asset']->id,
                        'purge_operation_key' => $purgeOperationKey,
                        'purge_exception' => $exception::class,
                        'rollback_exception' => $rollbackException::class,
                    ]);
                    throw new RuntimeException('Transfer failed and rollback requires recovery; no success response was issued.', 0, $rollbackException);
                }

                $artifactManifest->cleanup($transferOperationKey);
                throw new RuntimeException('Transfer was rolled back to the original User Gallery. Start a new transfer request.', 0, $exception);
            }

            if (UserMediaAsset::withTrashed()
                ->where('tenant_id', $tenantId)
                ->where('owner_user_id', $sourceOwnerId)
                ->whereKey($assetId)
                ->exists()) {
                app(RollbackMediaAssetTransfer::class)->execute(
                    'user', $tenantId, $sourceOwnerId, $assetId, 'site', 0, (int) $result['asset']->id, $purgeOperationKey,
                );
                $artifactManifest->cleanup($transferOperationKey);
                throw new RuntimeException('Transfer was rolled back because the source asset still existed after purge.');
            }
        }

        if ($requestedOperation === 'move') {
            $result['asset']->refresh();

            if ($publishOwnerNotification) {
                try {
                    DB::transaction(function () use ($assetId, $result, $actorId, $requestId, $tenantId): void {
                        app(EventBus::class)->publish(new UserMediaAssetTransferredToSite(
                            sourceAssetId: $assetId,
                            destinationAssetId: (int) $result['asset']->id,
                            originalOwnerUserId: (int) $result['original_owner_user_id'],
                            operationActorUserId: $actorId,
                            operation: 'move',
                            requestId: $requestId,
                            occurredAt: now()->toDateTimeImmutable(),
                        ), $tenantId);
                    });
                } catch (Throwable $notificationException) {
                    Log::warning('Media transfer completed but its notification could not be published.', [
                        'tenant_id' => $tenantId,
                        'source_asset_id' => $assetId,
                        'destination_asset_id' => (int) $result['asset']->id,
                        'request_id' => $requestId,
                        'exception' => $notificationException::class,
                    ]);
                }
            }
        }

        $artifactManifest->complete($transferOperationKey);

        return $result;
    }

    /**
     * @param array<int, string> $storedPaths
     */
    private function copyToPrivateStorage(
        FilesystemAdapter $disk,
        string $contents,
        string $tenantId,
        array &$storedPaths,
        string $operationKey,
    ): string {
        $path = 'site-media/'.$tenantId.'/'.Str::random(40);

        // Track the target before writing: a failed adapter may still leave a partial object.
        $storedPaths[] = $path;
        app(MediaTransferArtifactManifest::class)->recordPath($operationKey, 'media_private', $path);

        if (! $disk->put($path, $contents)) {
            throw new RuntimeException('Transferred media could not be stored.');
        }

        if (! hash_equals(hash('sha256', $contents), hash('sha256', (string) $disk->get($path)))) {
            throw new RuntimeException('Transferred media checksum verification failed.');
        }

        return $path;
    }

    /** @param array<int, string> $storedPaths */
    private function copyVersionsAndDerivatives(
        string $tenantId,
        int $sourceOwnerId,
        int $actorId,
        int $sourceAssetId,
        int $destinationAssetId,
        FilesystemAdapter $destinationDisk,
        array &$storedPaths,
        string $operationKey,
    ): void {
        $versionMap = [];

        $versions = DB::table('user_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $sourceOwnerId)
            ->where('asset_id', $sourceAssetId)
            ->orderBy('version_number')
            ->get();

        foreach ($versions as $version) {
            $versionDisk = Storage::disk((string) $version->storage_disk);
            $versionContents = $versionDisk->get((string) $version->original_path);
            $checksum = (string) $version->checksum_sha256;
            if ($checksum === '' || ! hash_equals($checksum, hash('sha256', $versionContents))) {
                throw new RuntimeException('Historical media version checksum verification failed.');
            }

            $path = $this->copyToPrivateStorage($destinationDisk, $versionContents, $tenantId, $storedPaths, $operationKey);
            $versionMap[(int) $version->id] = DB::table('site_media_asset_versions')->insertGetId([
                'tenant_id' => $tenantId,
                'asset_id' => $destinationAssetId,
                'version_number' => (int) $version->version_number,
                'storage_disk' => 'media_private',
                'original_path' => $path,
                'checksum_sha256' => $checksum,
                'byte_size' => (int) $version->byte_size,
                'created_by_user_id' => $actorId,
                'created_at' => $version->created_at,
            ]);
        }

        $derivatives = DB::table('user_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $sourceOwnerId)
            ->where('asset_id', $sourceAssetId)
            ->orderBy('id')
            ->get();

        foreach ($derivatives as $derivative) {
            $derivativeDisk = Storage::disk((string) $derivative->storage_disk);
            $derivativeContents = $derivativeDisk->get((string) $derivative->storage_path);
            $checksum = is_string($derivative->checksum_sha256) && $derivative->checksum_sha256 !== ''
                ? (string) $derivative->checksum_sha256
                : hash('sha256', $derivativeContents);

            if (! hash_equals($checksum, hash('sha256', $derivativeContents))) {
                throw new RuntimeException('Media derivative checksum verification failed.');
            }

            $path = $this->copyToPrivateStorage($destinationDisk, $derivativeContents, $tenantId, $storedPaths, $operationKey);
            DB::table('site_media_derivatives')->insert([
                'tenant_id' => $tenantId,
                'asset_id' => $destinationAssetId,
                'version_id' => $derivative->version_id === null ? null : ($versionMap[(int) $derivative->version_id] ?? null),
                'variant' => $derivative->variant,
                'mime_type' => $derivative->mime_type,
                'width' => $derivative->width,
                'height' => $derivative->height,
                'storage_disk' => 'media_private',
                'storage_path' => $path,
                'checksum_sha256' => $checksum,
                'watermark_preset_key' => $derivative->watermark_preset_key,
                'status' => $derivative->status,
                'created_at' => $derivative->created_at,
            ]);
        }
    }

    private function markSourceForPermanentPurge(UserMediaAsset $source): void
    {
        $source->delete();
    }
}
