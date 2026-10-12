<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Resources\Asset\MediaAssetResource;
use App\Http\Resources\Asset\MediaFolderResource;
use Modules\Asset\Application\Media\MediaLibraryService;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Identity\Application\Account\CurrentAccount;
use Symfony\Component\HttpFoundation\Response;

abstract class AbstractMediaController extends Controller
{
    abstract protected function libraryType(): LibraryType;

    public function index(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $filters = $request->validate([
            'folder_id' => ['sometimes', 'integer', 'min:1'],
            'mime_type' => ['sometimes', 'string', 'max:100'],
            'search' => ['sometimes', 'string', 'max:180'],
            'after' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'trash' => ['sometimes', 'boolean'],
        ]);
        $filters['trash'] = filter_var($filters['trash'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $result = $media->list($tenantId, $this->libraryType(), $ownerId, $filters);
        $result['data'] = array_map(static fn (array $asset): array => (new MediaAssetResource($asset))->resolve($request), $result['data']);
        return response()->json(['library' => $this->libraryType()->value, ...$result]);
    }

    public function upload(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.config('media.limits.max_file_size_kb', 51200), 'mimetypes:'.implode(',', config('media.limits.allowed_mimes', []))],
            'folder_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $asset = $media->upload($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $validated['file'], isset($validated['folder_id']) ? (int) $validated['folder_id'] : null);

        return response()->json(['asset' => (new MediaAssetResource($asset))->resolve($request)], 201);
    }

    public function versions(Request $request, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        return response()->json(['versions' => $media->versions($tenantId, $this->libraryType(), $ownerId, $assetId)]);
    }

    public function newVersion(Request $request, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.config('media.limits.max_file_size_kb', 51200), 'mimetypes:'.implode(',', config('media.limits.allowed_mimes', []))],
        ]);
        return response()->json(['asset' => $media->saveNewVersion($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $assetId, $validated['file'])]);
    }

    public function folders(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $folders = $media->folders($tenantId, $this->libraryType(), $ownerId);
        return response()->json(['folders' => array_map(static fn (array $folder): array => (new MediaFolderResource($folder))->resolve($request), $folders)]);
    }

    public function createFolder(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:160'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $folder = $media->createFolder($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $validated['name'], isset($validated['parent_id']) ? (int) $validated['parent_id'] : null);
        return response()->json(['folder' => (new MediaFolderResource($folder))->resolve($request)], 201);
    }

    public function moveFolder(Request $request, int $folderId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'parent_id' => ['nullable', 'integer', 'min:1'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
        ]);
        return response()->json(['folder' => $media->moveFolder($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $folderId, isset($validated['parent_id']) ? (int) $validated['parent_id'] : null, (int) ($validated['sort_order'] ?? 0))]);
    }

    public function destroy(Request $request, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $media->trash($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $assetId);
        return response()->json(['deleted' => true]);
    }

    public function restore(Request $request, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $media->restore($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $assetId);
        return response()->json(['restored' => true]);
    }

    public function bulk(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'action' => ['required', 'in:trash'],
            'asset_ids' => ['required', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $count = $media->bulkTrash($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $validated['asset_ids']);
        return response()->json(['affected' => $count]);
    }

    public function preview(Request $request, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): Response
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $preview = $media->preview($tenantId, $this->libraryType(), $ownerId, $assetId);
        return response($preview['bytes'], 200, [
            'Content-Type' => $preview['mime_type'],
            'Cache-Control' => 'private, max-age=60',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{string, int|null} */
    protected function context(Request $request, CurrentAccount $accounts): array
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');
        $userId = (int) $request->user()->getAuthIdentifier();

        return [(string) $account->tenant_id, $this->libraryType() === LibraryType::USER ? $userId : null];
    }
}
