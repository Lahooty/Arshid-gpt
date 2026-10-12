<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Infrastructure\Persistence\Eloquent\MediaAssetModel;
use Modules\Asset\Infrastructure\Persistence\Eloquent\MediaFolderModel;
use Modules\Asset\Infrastructure\Queue\ProcessMediaAssetJob;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MediaLibraryService
{
    /** @return array<string, mixed> */
    public function upload(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, UploadedFile $file, ?int $folderId, ?string $alt): array
    {
        if ($library->requiresOwner() && $ownerId !== $actorId) {
            throw new AccessDeniedHttpException('User media must belong to the authenticated user.');
        }

        if ($folderId !== null) {
            $folder = MediaFolderModel::query()->forLibrary($tenantId, $library->value, $ownerId)->find($folderId);
            if ($folder === null) {
                throw new NotFoundHttpException('Folder not found in this media library.');
            }
        }

        $disk = $library->storageDisk();
        $key = $library->value.'/'.$tenantId.'/'.($ownerId ?? 'site').'/'.now()->format('Y/m').'/'.Str::uuid().'.'.$file->guessExtension();
        $stored = Storage::disk($disk)->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']);
        if ($stored === false) {
            throw new \RuntimeException('Unable to store uploaded media.');
        }

        $absolutePath = $file->getRealPath();
        $checksum = is_string($absolutePath) ? hash_file('sha256', $absolutePath) : false;
        if (! is_string($checksum)) {
            Storage::disk($disk)->delete($stored);
            throw new \RuntimeException('Unable to calculate media checksum.');
        }

        try {
            $asset = DB::transaction(fn (): MediaAssetModel => MediaAssetModel::query()->create([
                'tenant_id' => $tenantId,
                'library_type' => $library->value,
                'owner_user_id' => $ownerId,
                'folder_id' => $folderId,
                'created_by' => $actorId,
                'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                'disk' => $disk,
                'storage_path' => $stored,
                'mime_type' => (string) $file->getMimeType(),
                'extension' => $file->guessExtension(),
                'file_size' => (int) $file->getSize(),
                'checksum_sha256' => $checksum,
                'alt_override' => $alt,
                'metadata' => ['original_mime_type' => $file->getClientMimeType()],
                'processing_status' => 'pending',
            ]));
        } catch (\Throwable $exception) {
            Storage::disk($disk)->delete($stored);
            throw $exception;
        }

        $this->audit($tenantId, $actorId, $library, (int) $asset->id, $folderId, 'asset.uploaded', [
            'file_size' => $asset->file_size,
            'mime_type' => $asset->mime_type,
        ]);

        ProcessMediaAssetJob::dispatch((int) $asset->id, $tenantId, $library->value, $ownerId);

        return $asset->toArray();
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null} */
    public function list(string $tenantId, LibraryType $library, ?int $ownerId, array $filters): array
    {
        $query = MediaAssetModel::query()->forLibrary($tenantId, $library->value, $ownerId)
            ->withTrashed()
            ->when(($filters['trash'] ?? false) === true, fn ($q) => $q->whereNotNull('deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->when(isset($filters['folder_id']), fn ($q) => $q->where('folder_id', $filters['folder_id']))
            ->when(isset($filters['mime_type']), fn ($q) => $q->where('mime_type', 'like', $filters['mime_type'].'%'))
            ->when(isset($filters['search']), fn ($q) => $q->whereRaw('LOWER(original_filename) LIKE LOWER(?)', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $filters['search']).'%'))
            ->when(isset($filters['after']), fn ($q) => $q->where('id', '<', $filters['after']))
            ->orderByDesc('id');

        $items = $query->limit(min((int) ($filters['per_page'] ?? 30), 100))->get();

        return ['data' => $items->map(static fn (MediaAssetModel $asset): array => $asset->toArray())->all(),
            'next_cursor' => $items->count() === min((int) ($filters['per_page'] ?? 30), 100) ? (string) $items->last()->id : null];
    }

    public function moveToTrash(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $assetId): void
    {
        $asset = MediaAssetModel::query()->forLibrary($tenantId, $library->value, $ownerId)->find($assetId);
        if ($asset === null) {
            throw new NotFoundHttpException('Media asset not found.');
        }
        $asset->delete();
        $this->audit($tenantId, $actorId, $library, $assetId, $asset->folder_id, 'asset.trashed');
    }

    public function restore(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, int $assetId): void
    {
        $asset = MediaAssetModel::onlyTrashed()->forLibrary($tenantId, $library->value, $ownerId)->find($assetId);
        if ($asset === null) {
            throw new NotFoundHttpException('Trashed media asset not found.');
        }
        $asset->restore();
        $this->audit($tenantId, $actorId, $library, $assetId, $asset->folder_id, 'asset.restored');
    }

    /** @return list<array<string, mixed>> */
    public function folders(string $tenantId, LibraryType $library, ?int $ownerId): array
    {
        return MediaFolderModel::query()->forLibrary($tenantId, $library->value, $ownerId)
            ->orderBy('parent_id')->orderBy('sort_order')->orderBy('name')->get()->toArray();
    }

    public function createFolder(string $tenantId, int $actorId, LibraryType $library, ?int $ownerId, string $name, ?int $parentId): array
    {
        if ($library->requiresOwner() && $ownerId !== $actorId) {
            throw new AccessDeniedHttpException('User media folders must belong to the authenticated user.');
        }
        if ($parentId !== null && ! MediaFolderModel::query()->forLibrary($tenantId, $library->value, $ownerId)->whereKey($parentId)->exists()) {
            throw new NotFoundHttpException('Parent folder not found in this library.');
        }

        $folder = MediaFolderModel::query()->create([
            'tenant_id' => $tenantId,
            'library_type' => $library->value,
            'owner_user_id' => $ownerId,
            'parent_id' => $parentId,
            'name' => trim($name),
        ]);
        $this->audit($tenantId, $actorId, $library, null, (int) $folder->id, 'folder.created');

        return $folder->toArray();
    }

    /** @param array<string, mixed> $details */
    public function audit(string $tenantId, int $actorId, LibraryType $library, ?int $assetId, ?int $folderId, string $action, array $details = []): void
    {
        DB::table('media_audit_logs')->insert([
            'tenant_id' => $tenantId,
            'library_type' => $library->value,
            'actor_user_id' => $actorId,
            'asset_id' => $assetId,
            'folder_id' => $folderId,
            'action' => $action,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'request_id' => request()->attributes->get('request_id'),
            'created_at' => now(),
        ]);
    }
}
