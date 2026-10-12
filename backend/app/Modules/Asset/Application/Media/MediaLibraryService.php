<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaFolder;
use Modules\Asset\Infrastructure\Queue\ProcessMediaAssetJob;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MediaLibraryService
{
    /** @return array<string, mixed> */
    public function upload(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, UploadedFile $file, ?int $folderId): array
    {
        $disk = $library->disk();
        if ($library === LibraryType::SITE) {
            if ($folderId !== null && ! SiteMediaFolder::query()->forTenant($tenantId)->whereKey($folderId)->exists()) {
                throw new NotFoundHttpException('Folder not found in site media library.');
            }
        } elseif ($ownerId !== $actorId || ($folderId !== null && ! UserMediaFolder::query()->forOwner($tenantId, (int) $ownerId)->whereKey($folderId)->exists())) {
            throw new NotFoundHttpException('Folder not found in your media library.');
        }

        $prefix = $library === LibraryType::SITE
            ? 'site-media/'.$tenantId
            : 'user-media/'.$tenantId.'/'.$ownerId;
        $extension = $file->guessExtension() ?: 'bin';
        $path = $prefix.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.$extension;
        $stored = Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);
        if ($stored === false) {
            throw new \RuntimeException('Unable to store uploaded media.');
        }
        $realPath = $file->getRealPath();
        $checksum = is_string($realPath) ? hash_file('sha256', $realPath) : false;
        if (! is_string($checksum)) {
            Storage::disk($disk)->delete($stored);
            throw new \RuntimeException('Unable to calculate media checksum.');
        }

        try {
            $asset = DB::transaction(function () use ($tenantId, $actorId, $library, $ownerId, $file, $folderId, $disk, $stored, $checksum): SiteMediaAsset|UserMediaAsset {
                $attributes = [
                    'tenant_id' => $tenantId,
                    'folder_id' => $folderId,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime_type' => (string) $file->getMimeType(),
                    'extension' => $file->guessExtension(),
                    'byte_size' => (int) $file->getSize(),
                    'checksum_sha256' => $checksum,
                    'storage_disk' => $disk,
                    'original_path' => $stored,
                    'processing_status' => 'pending',
                    'metadata' => ['original_mime_type' => $file->getClientMimeType()],
                ];

                if ($library === LibraryType::SITE) {
                    $asset = SiteMediaAsset::query()->create([...$attributes, 'uploaded_by_user_id' => $actorId]);
                    DB::table('site_media_asset_versions')->insert([
                        'tenant_id' => $tenantId, 'asset_id' => $asset->id, 'version_number' => 1,
                        'storage_disk' => $disk, 'original_path' => $stored, 'checksum_sha256' => $checksum,
                        'byte_size' => $file->getSize(), 'created_by_user_id' => $actorId, 'created_at' => now(),
                    ]);
                } else {
                    $asset = UserMediaAsset::query()->create([...$attributes, 'owner_user_id' => $ownerId]);
                    DB::table('user_media_asset_versions')->insert([
                        'tenant_id' => $tenantId, 'owner_user_id' => $ownerId, 'asset_id' => $asset->id,
                        'version_number' => 1, 'storage_disk' => $disk, 'original_path' => $stored,
                        'checksum_sha256' => $checksum, 'byte_size' => $file->getSize(), 'created_at' => now(),
                    ]);
                }

                return $asset;
            });
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($stored);
            throw $exception;
        }

        $this->audit($tenantId, $actorId, $library, (int) $asset->id, $folderId, 'asset.uploaded', ['mime_type' => $asset->mime_type, 'byte_size' => $asset->byte_size]);
        ProcessMediaAssetJob::dispatch((int) $asset->id, $tenantId, $library->value, $ownerId);

        return $this->normalize($asset, $library);
    }

    /** @param array<string, mixed> $filters
     *  @return array{data: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function list(string $tenantId, LibraryType $library, ?int $ownerId, array $filters): array
    {
        $query = $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($tenantId)
            : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId);
        if (($filters['trash'] ?? false) === true) {
            $query->onlyTrashed();
        }
        $query->when(isset($filters['folder_id']), fn ($q) => $q->where('folder_id', $filters['folder_id']))
            ->when(isset($filters['mime_type']), fn ($q) => $q->where('mime_type', 'like', $filters['mime_type'].'%'))
            ->when(isset($filters['search']), fn ($q) => $q->whereRaw('LOWER(original_name) LIKE LOWER(?)', ['%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $filters['search']).'%']))
            ->when(isset($filters['after']), fn ($q) => $q->where('id', '<', $filters['after']))
            ->orderByDesc('id');
        $limit = min(max((int) ($filters['per_page'] ?? 30), 1), 100);
        $items = $query->limit($limit)->get();
        $data = $items->map(fn ($asset): array => $this->normalize($asset, $library))->all();

        return ['data' => $data, 'next_cursor' => count($data) === $limit ? (string) $items->last()->id : null];
    }

    /** @return list<array<string, mixed>> */
    public function folders(string $tenantId, LibraryType $library, ?int $ownerId): array
    {
        $query = $library === LibraryType::SITE
            ? SiteMediaFolder::query()->forTenant($tenantId)
            : UserMediaFolder::query()->forOwner($tenantId, (int) $ownerId);
        return $query->orderBy('parent_id')->orderBy('sort_order')->orderBy('name')->get()->map(static fn ($folder): array => $folder->toArray())->all();
    }

    /** @return array<string, mixed> */
    public function createFolder(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, string $name, ?int $parentId): array
    {
        $slug = Str::slug($name) ?: Str::lower(Str::random(10));
        if ($library === LibraryType::SITE) {
            if ($parentId !== null && ! SiteMediaFolder::query()->forTenant($tenantId)->whereKey($parentId)->exists()) {
                throw new NotFoundHttpException('Parent folder not found.');
            }
            $folder = SiteMediaFolder::query()->create(['tenant_id' => $tenantId, 'parent_id' => $parentId, 'name' => trim($name), 'slug' => $slug]);
        } else {
            if ($parentId !== null && ! UserMediaFolder::query()->forOwner($tenantId, (int) $ownerId)->whereKey($parentId)->exists()) {
                throw new NotFoundHttpException('Parent folder not found.');
            }
            $folder = UserMediaFolder::query()->create(['tenant_id' => $tenantId, 'owner_user_id' => $ownerId, 'parent_id' => $parentId, 'name' => trim($name), 'slug' => $slug]);
        }
        $this->audit($tenantId, $actorId, $library, null, (int) $folder->id, 'folder.created');

        return $folder->toArray();
    }


    public function moveFolder(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $folderId, ?int $parentId, int $sortOrder): array
    {
        $folder = $library === LibraryType::SITE
            ? SiteMediaFolder::query()->forTenant($tenantId)->find($folderId)
            : UserMediaFolder::query()->forOwner($tenantId, (int) $ownerId)->find($folderId);
        if ($folder === null) throw new NotFoundHttpException('Folder not found in this library.');

        if ($parentId !== null) {
            if ($parentId === $folderId) abort(422, 'A folder cannot be its own parent.');
            $parent = $library === LibraryType::SITE
                ? SiteMediaFolder::query()->forTenant($tenantId)->find($parentId)
                : UserMediaFolder::query()->forOwner($tenantId, (int) $ownerId)->find($parentId);
            if ($parent === null) throw new NotFoundHttpException('Target parent folder not found.');
            $ancestorId = $parent->parent_id;
            $depth = 0;
            while ($ancestorId !== null && $depth < 100) {
                if ((int) $ancestorId === $folderId) abort(422, 'Moving this folder would create a hierarchy cycle.');
                $ancestor = $library === LibraryType::SITE
                    ? SiteMediaFolder::query()->forTenant($tenantId)->find((int) $ancestorId)
                    : UserMediaFolder::query()->forOwner($tenantId, (int) $ownerId)->find((int) $ancestorId);
                $ancestorId = $ancestor?->parent_id;
                $depth++;
            }
            if ($depth >= 100) abort(422, 'Folder hierarchy depth limit exceeded.');
        }

        $folder->forceFill(['parent_id' => $parentId, 'sort_order' => max(0, min(1000000, $sortOrder))])->save();
        $this->audit($tenantId, $actorId, $library, null, $folderId, 'folder.moved', ['parent_id' => $parentId, 'sort_order' => $sortOrder]);

        return $folder->toArray();
    }

    public function trash(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $assetId): void
    {
        $asset = $this->find($tenantId, $library, $ownerId, $assetId);
        if ($asset === null) {
            throw new NotFoundHttpException('Media asset not found in this library.');
        }
        $asset->delete();
        $this->audit($tenantId, $actorId, $library, $assetId, $asset->folder_id, 'asset.trashed');
    }

    /** @param list<int> $assetIds */
    public function bulkTrash(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, array $assetIds): int
    {
        $ids = array_values(array_unique($assetIds));
        $query = $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($tenantId)
            : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId);
        $assets = $query->whereIn('id', $ids)->get();
        if ($assets->count() !== count($ids)) {
            throw new NotFoundHttpException('One or more assets were not found in this library.');
        }

        return DB::transaction(function () use ($assets, $tenantId, $actorId, $library): int {
            foreach ($assets as $asset) {
                $asset->delete();
                $this->audit($tenantId, $actorId, $library, (int) $asset->id, $asset->folder_id, 'asset.trashed');
            }
            return $assets->count();
        });
    }

    public function restore(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $assetId): void
    {
        $query = $library === LibraryType::SITE
            ? SiteMediaAsset::onlyTrashed()->forTenant($tenantId)
            : UserMediaAsset::onlyTrashed()->forOwner($tenantId, (int) $ownerId);
        $asset = $query->find($assetId);
        if ($asset === null) {
            throw new NotFoundHttpException('Trashed media asset not found in this library.');
        }
        $asset->restore();
        $this->audit($tenantId, $actorId, $library, $assetId, $asset->folder_id, 'asset.restored');
    }

    /** @return array{bytes: string, mime_type: string} */
    public function preview(string $tenantId, LibraryType $library, ?int $ownerId, int $assetId): array
    {
        $asset = $this->find($tenantId, $library, $ownerId, $assetId);
        if ($asset === null) {
            throw new NotFoundHttpException('Media asset not found in this library.');
        }
        abort_unless(str_starts_with((string) $asset->mime_type, 'image/'), 415, 'Only image previews are supported.');
        $table = $library === LibraryType::SITE ? 'site_media_derivatives' : 'user_media_derivatives';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId)->where('variant', 'thumbnail')->where('status', 'ready')->orderByDesc('created_at');
        if ($library === LibraryType::USER) {
            $query->where('owner_user_id', $ownerId);
        }
        $derivative = $query->first();
        if ($derivative !== null) {
            return ['bytes' => Storage::disk($derivative->storage_disk)->get($derivative->storage_path), 'mime_type' => (string) $derivative->mime_type];
        }
        return ['bytes' => Storage::disk($asset->storage_disk)->get($asset->original_path), 'mime_type' => (string) $asset->mime_type];
    }



    /** @return list<array{version_number: int, file_size: int, created_at: string|null, checksum_sha256: string}> */
    public function versions(string $tenantId, LibraryType $library, ?int $ownerId, int $assetId): array
    {
        if ($this->find($tenantId, $library, $ownerId, $assetId) === null) {
            throw new NotFoundHttpException('Media asset not found in this library.');
        }
        $table = $library === LibraryType::SITE ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $query = DB::table($table)->where('tenant_id', $tenantId)->where('asset_id', $assetId);
        if ($library === LibraryType::USER) $query->where('owner_user_id', $ownerId);
        return $query->orderByDesc('version_number')->get()->map(static fn ($version): array => [
            'version_number' => (int) $version->version_number,
            'file_size' => (int) $version->byte_size,
            'created_at' => $version->created_at === null ? null : (string) $version->created_at,
            'checksum_sha256' => (string) $version->checksum_sha256,
        ])->all();
    }

    public function saveNewVersion(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $assetId, UploadedFile $file): array
    {
        $asset = $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($tenantId)->find($assetId)
            : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId)->find($assetId);
        if ($asset === null) throw new NotFoundHttpException('Media asset not found in this library.');

        $realPath = $file->getRealPath();
        $checksum = is_string($realPath) ? hash_file('sha256', $realPath) : false;
        if (! is_string($checksum)) throw new \RuntimeException('Unable to calculate media checksum.');
        $versionTable = $library === LibraryType::SITE ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $versionQuery = DB::table($versionTable)->where('tenant_id', $tenantId)->where('asset_id', $assetId);
        if ($library === LibraryType::USER) $versionQuery->where('owner_user_id', $ownerId);
        $nextVersion = ((int) $versionQuery->max('version_number')) + 1;
        $disk = (string) $asset->storage_disk;
        $prefix = $library === LibraryType::SITE ? 'site-media/'.$tenantId : 'user-media/'.$tenantId.'/'.$ownerId;
        $path = $prefix.'/'.now()->format('Y/m').'/'.Str::uuid().'.'.($file->guessExtension() ?: 'bin');
        $stored = Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path), ['visibility' => 'private']);
        if ($stored === false) throw new \RuntimeException('Unable to store media version.');

        try {
            DB::transaction(function () use ($tenantId, $actorId, $library, $ownerId, $asset, $versionTable, $nextVersion, $disk, $stored, $checksum, $file): void {
                $version = [
                    'tenant_id' => $tenantId, 'asset_id' => $asset->id, 'version_number' => $nextVersion,
                    'storage_disk' => $disk, 'original_path' => $stored, 'checksum_sha256' => $checksum,
                    'byte_size' => (int) $file->getSize(), 'created_at' => now(),
                ];
                if ($library === LibraryType::SITE) $version['created_by_user_id'] = $actorId;
                else $version['owner_user_id'] = $ownerId;
                DB::table($versionTable)->insert($version);

                $asset->forceFill([
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime_type' => (string) $file->getMimeType(), 'extension' => $file->guessExtension(),
                    'byte_size' => (int) $file->getSize(), 'checksum_sha256' => $checksum,
                    'storage_disk' => $disk, 'original_path' => $stored, 'processing_status' => 'pending',
                ])->save();
            });
        } catch (\\Throwable $exception) {
            Storage::disk($disk)->delete($stored);
            throw $exception;
        }
        $this->audit($tenantId, $actorId, $library, $assetId, $asset->folder_id, 'asset.version_created', ['version_number' => $nextVersion]);
        ProcessMediaAssetJob::dispatch($assetId, $tenantId, $library->value, $ownerId);

        $fresh = $asset->fresh() ?? $asset;
        return $this->normalize($fresh, $library);
    }


    public function resolveUsageAlt(string $tenantId, int $assetId, string $contentType, string $contentId, string $usageKey, ?string $pageH1): string
    {
        $asset = SiteMediaAsset::query()->forTenant($tenantId)->find($assetId);
        if ($asset === null) throw new NotFoundHttpException('Site media asset not found.');
        $usage = DB::table('site_media_usages')->where('tenant_id', $tenantId)->where('asset_id', $assetId)
            ->where('content_type', $contentType)->where('content_id', $contentId)->where('usage_key', $usageKey)->first();
        $override = $usage !== null && (bool) $usage->alt_override_set ? (string) $usage->alt_override : null;
        return app(MediaAltTextResolver::class)->resolve($override, $pageH1, (string) $asset->original_name);
    }

    /** @return array{asset_id: int, reused: bool, usages: list<array<string, mixed>>, previous_alt: string|null} */
    public function altUsageHistory(string $tenantId, int $assetId): array
    {
        abort_unless(SiteMediaAsset::query()->forTenant($tenantId)->whereKey($assetId)->exists(), 404, 'Site media asset not found.');
        $usages = DB::table('site_media_usages')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get(['id', 'content_type', 'content_id', 'usage_key', 'alt_override', 'alt_override_set', 'updated_at'])
            ->map(static fn (object $usage): array => [
                'id' => (int) $usage->id,
                'content_type' => (string) $usage->content_type,
                'content_id' => (string) $usage->content_id,
                'usage_key' => (string) $usage->usage_key,
                'alt' => (bool) $usage->alt_override_set && trim((string) $usage->alt_override) !== '' ? trim((string) $usage->alt_override) : null,
                'updated_at' => $usage->updated_at,
            ])->all();
        $previousAlt = null;
        foreach ($usages as $usage) {
            if (is_string($usage['alt']) && trim($usage['alt']) !== '') {
                $previousAlt = $usage['alt'];
                break;
            }
        }

        return ['asset_id' => $assetId, 'reused' => count($usages) > 0, 'usages' => $usages, 'previous_alt' => $previousAlt];
    }

    public function saveAltUsage(
        string $tenantId,
        int $actorId,
        int $assetId,
        string $contentType,
        string $contentId,
        string $usageKey,
        string $altMode,
        ?int $previousUsageId,
        ?string $alt,
    ): array {
        abort_unless(SiteMediaAsset::query()->forTenant($tenantId)->whereKey($assetId)->exists(), 404, 'Site media asset not found.');

        if ($altMode === 'previous') {
            $previous = DB::table('site_media_usages')
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('id', $previousUsageId)
                ->where('alt_override_set', true)
                ->whereNotNull('alt_override')
                ->first(['alt_override']);
            abort_if($previous === null || trim((string) $previous->alt_override) === '', 422, 'No reusable Alt text exists for this image.');
            $alt = trim((string) $previous->alt_override);
        }

        abort_if(! is_string($alt) || trim($alt) === '', 422, 'Alt text is required.');
        $alt = trim($alt);

        DB::table('site_media_usages')->updateOrInsert(
            ['tenant_id' => $tenantId, 'asset_id' => $assetId, 'content_type' => $contentType, 'content_id' => $contentId, 'usage_key' => $usageKey],
            ['alt_override' => $alt, 'alt_override_set' => true, 'updated_at' => now(), 'created_at' => now()],
        );
        $this->audit($tenantId, $actorId, LibraryType::SITE, $assetId, null, 'asset.alt_usage_updated', ['content_type' => $contentType, 'content_id' => $contentId, 'usage_key' => $usageKey, 'alt_mode' => $altMode]);
        return ['saved' => true, 'alt' => $alt, 'alt_mode' => $altMode];
    }

    private function find(string $tenantId, LibraryType $library, ?int $ownerId, int $assetId): SiteMediaAsset|UserMediaAsset|null
    {
        return $library === LibraryType::SITE
            ? SiteMediaAsset::query()->forTenant($tenantId)->find($assetId)
            : UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId)->find($assetId);
    }

    /** @return array<string, mixed> */
    private function normalize(SiteMediaAsset|UserMediaAsset $asset, LibraryType $library): array
    {
        return [
            'id' => (int) $asset->id,
            'library_type' => $library->value,
            'original_filename' => (string) $asset->original_name,
            'mime_type' => (string) $asset->mime_type,
            'file_size' => (int) $asset->byte_size,
            'width' => $asset->width,
            'height' => $asset->height,
            'folder_id' => $asset->folder_id,
            'processing_status' => $asset->processing_status,
            'created_at' => $asset->created_at?->toISOString(),
            'alt_override' => null,
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function audit(string $tenantId, int $actorId, LibraryType $library, ?int $assetId, ?int $folderId, string $action, array $metadata = []): void
    {
        $values = [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorId,
            'asset_id' => $assetId,
            'request_id' => request()->attributes->get('request_id'),
            'action' => $action,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ];
        if ($library === LibraryType::SITE) {
            $values['folder_id'] = $folderId;
            DB::table('site_media_audit_events')->insert($values);
            return;
        }
        $values['owner_user_id'] = (int) request()->user()->getAuthIdentifier();
        DB::table('user_media_audit_events')->insert($values);
    }
}
