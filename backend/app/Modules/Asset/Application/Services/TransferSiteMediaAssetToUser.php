<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use DomainException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaUsage;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaFolder;
use RuntimeException;
use Throwable;

final class TransferSiteMediaAssetToUser
{
    /**
     * @return array{asset: UserMediaAsset, operation: string, usage_count: int}
     */
    public function execute(
        string $tenantId,
        int $actorId,
        int $assetId,
        ?int $destinationFolderId,
        string $requestedOperation,
        ?string $requestId,
    ): array {
        if (! in_array($requestedOperation, ['copy', 'move'], true)) {
            throw new DomainException('Unsupported media transfer operation.');
        }

        $storedPaths = [];

        try {
            return DB::transaction(function () use (
                $tenantId,
                $actorId,
                $assetId,
                $destinationFolderId,
                $requestedOperation,
                $requestId,
                &$storedPaths,
            ): array {
                $source = SiteMediaAsset::query()
                    ->where('tenant_id', $tenantId)
                    ->lockForUpdate()
                    ->find($assetId);

                if ($source === null) {
                    throw new DomainException('Source site media asset was not found.');
                }

                if ($destinationFolderId !== null) {
                    $folder = UserMediaFolder::query()
                        ->where('tenant_id', $tenantId)
                        ->where('owner_user_id', $actorId)
                        ->lockForUpdate()
                        ->find($destinationFolderId);

                    if ($folder === null) {
                        throw new DomainException('Destination user media folder was not found.');
                    }
                }

                $usageCount = SiteMediaUsage::query()
                    ->where('tenant_id', $tenantId)
                    ->where('asset_id', $assetId)
                    ->count();

                $watermarkReferenceCount = DB::table('site_media_watermark_presets')
                    ->where('tenant_id', $tenantId)
                    ->where('logo_asset_id', $assetId)
                    ->count();

                $usageCount += $watermarkReferenceCount;

                if ($requestedOperation === 'move') {
                    app(MediaAssetTransferPolicy::class)->assertMoveAllowed($usageCount);
                }

                $disk = Storage::disk('media_private');
                $contents = $disk->get((string) $source->original_path);
                $sourceChecksum = (string) $source->checksum_sha256;

                if (! hash_equals($sourceChecksum, hash('sha256', $contents))) {
                    throw new RuntimeException('Source media checksum verification failed.');
                }

                $destinationPath = $this->copyToPrivateStorage(
                    $disk,
                    $contents,
                    $tenantId,
                    $actorId,
                    $storedPaths,
                );

                $metadata = is_array($source->metadata) ? $source->metadata : [];
                unset($metadata['alt'], $metadata['alt_text']);
                $metadata['robots'] = 'noindex, nofollow, noarchive';
                $metadata['transferred_from'] = [
                    'library' => 'site',
                    'asset_id' => (int) $source->id,
                ];

                $destination = UserMediaAsset::query()->create([
                    'tenant_id' => $tenantId,
                    'owner_user_id' => $actorId,
                    'folder_id' => $destinationFolderId,
                    'original_name' => $source->original_name,
                    'mime_type' => $source->mime_type,
                    'extension' => $source->extension,
                    'byte_size' => $source->byte_size,
                    'checksum_sha256' => $sourceChecksum,
                    'width' => $source->width,
                    'height' => $source->height,
                    'storage_disk' => 'media_private',
                    'original_path' => $destinationPath,
                    'processing_status' => $source->processing_status,
                    'metadata' => $metadata,
                ]);

                $this->copyVersionsAndDerivatives(
                    $tenantId,
                    $actorId,
                    (int) $source->id,
                    (int) $destination->id,
                    $disk,
                    $storedPaths,
                );

                if ($requestedOperation === 'move') {
                    $this->permanentlyDeleteSource($source, $tenantId);
                }

                DB::table('site_media_audit_events')->insert([
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $actorId,
                    'asset_id' => $assetId,
                    'action' => 'asset.transferred_to_user_media',
                    'request_id' => $requestId,
                    'metadata' => json_encode([
                        'operation' => $requestedOperation,
                        'destination_asset_id' => (int) $destination->id,
                        'destination_owner_user_id' => $actorId,
                        'source_asset_id' => $assetId,
                        'usage_count' => $usageCount,
                        'checksum_sha256' => $sourceChecksum,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                DB::table('user_media_audit_events')->insert([
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $actorId,
                    'owner_user_id' => $actorId,
                    'asset_id' => (int) $destination->id,
                    'action' => 'asset.received_from_site_media',
                    'request_id' => $requestId,
                    'metadata' => json_encode([
                        'operation' => $requestedOperation,
                        'source_asset_id' => $assetId,
                        'source_library' => 'site',
                        'checksum_sha256' => $sourceChecksum,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                return [
                    'asset' => $destination->refresh(),
                    'operation' => $requestedOperation,
                    'usage_count' => $usageCount,
                ];
            }, 1);
        } catch (Throwable $exception) {
            foreach ($storedPaths as $path) {
                Storage::disk('media_private')->delete($path);
            }

            throw $exception;
        }
    }

    /**
     * @param array<int, string> $storedPaths
     */
    private function copyToPrivateStorage(
        FilesystemAdapter $disk,
        string $contents,
        string $tenantId,
        int $ownerId,
        array &$storedPaths,
    ): string {
        $path = 'user-media/'.$tenantId.'/'.$ownerId.'/'.Str::random(40);

        if (! $disk->put($path, $contents)) {
            throw new RuntimeException('Transferred media could not be stored.');
        }

        $storedPaths[] = $path;

        if (! hash_equals(hash('sha256', $contents), hash('sha256', (string) $disk->get($path)))) {
            throw new RuntimeException('Transferred media checksum verification failed.');
        }

        return $path;
    }

    /**
     * @param array<int, string> $storedPaths
     */
    private function copyVersionsAndDerivatives(
        string $tenantId,
        int $ownerId,
        int $sourceAssetId,
        int $destinationAssetId,
        mixed $disk,
        array &$storedPaths,
    ): void {
        $versionMap = [];

        $versions = DB::table('site_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $sourceAssetId)
            ->orderBy('version_number')
            ->get();

        foreach ($versions as $version) {
            $contents = $disk->get((string) $version->original_path);
            if (! hash_equals((string) $version->checksum_sha256, hash('sha256', $contents))) {
                throw new RuntimeException('Historical media version checksum verification failed.');
            }

            $path = $this->copyToPrivateStorage($disk, $contents, $tenantId, $ownerId, $storedPaths);
            $versionMap[(int) $version->id] = DB::table('user_media_asset_versions')->insertGetId([
                'tenant_id' => $tenantId,
                'owner_user_id' => $ownerId,
                'asset_id' => $destinationAssetId,
                'version_number' => (int) $version->version_number,
                'storage_disk' => 'media_private',
                'original_path' => $path,
                'checksum_sha256' => (string) $version->checksum_sha256,
                'byte_size' => (int) $version->byte_size,
                'created_at' => $version->created_at,
            ]);
        }

        $derivatives = DB::table('site_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $sourceAssetId)
            ->orderBy('id')
            ->get();

        foreach ($derivatives as $derivative) {
            $contents = $disk->get((string) $derivative->storage_path);
            $checksum = $derivative->checksum_sha256;
            if (! is_string($checksum) || preg_match('/^[a-f0-9]{64}$/D', $checksum) !== 1) {
                throw new RuntimeException('Media derivative is missing a valid SHA-256 checksum.');
            }
            if (! hash_equals($checksum, hash('sha256', $contents))) {
                throw new RuntimeException('Media derivative checksum verification failed.');
            }

            $path = $this->copyToPrivateStorage($disk, $contents, $tenantId, $ownerId, $storedPaths);
            DB::table('user_media_derivatives')->insert([
                'tenant_id' => $tenantId,
                'owner_user_id' => $ownerId,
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

    private function permanentlyDeleteSource(SiteMediaAsset $source, string $tenantId): void
    {
        $paths = [[(string) $source->storage_disk, (string) $source->original_path]];

        foreach (DB::table('site_media_asset_versions')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $source->id)
            ->get(['storage_disk', 'original_path']) as $version) {
            $paths[] = [(string) $version->storage_disk, (string) $version->original_path];
        }

        foreach (DB::table('site_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $source->id)
            ->get(['storage_disk', 'storage_path']) as $derivative) {
            $paths[] = [(string) $derivative->storage_disk, (string) $derivative->storage_path];
        }

        foreach (array_unique(array_map(static fn (array $path): string => $path[0].'|'.$path[1], $paths)) as $entry) {
            [$diskName, $path] = explode('|', $entry, 2);
            if ($path !== '' && Storage::disk($diskName)->exists($path) && ! Storage::disk($diskName)->delete($path)) {
                throw new RuntimeException('Source media file could not be permanently deleted.');
            }
        }

        $source->forceDelete();
    }

}
