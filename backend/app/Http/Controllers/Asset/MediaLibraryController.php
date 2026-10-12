<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Asset\Application\Media\MediaLibraryService;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Identity\Application\Account\CurrentAccount;

final class MediaLibraryController extends Controller
{
    public function index(Request $request, string $library, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $filters = $request->validate([
            'folder_id' => ['sometimes', 'integer', 'min:1'],
            'mime_type' => ['sometimes', 'string', 'max:100'],
            'search' => ['sometimes', 'string', 'max:180'],
            'after' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],\n            'trash' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['library' => $type->value, ...$media->list($tenantId, $type, $ownerId, $filters)]);
    }

    public function upload(Request $request, string $library, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.config('media.limits.max_file_size_kb', 51200), 'mimetypes:'.implode(',', config('media.limits.allowed_mimes', []))],
            'folder_id' => ['nullable', 'integer', 'min:1'],
            'alt' => ['nullable', 'string', 'max:2000'],
        ]);
        $asset = $media->upload($tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId, $validated['file'], $validated['folder_id'] ?? null, $validated['alt'] ?? null);

        return response()->json(['asset' => $asset], 201);
    }

    public function profileMedia(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->userContext($request, $accounts);
        return response()->json(['profile_media' => $media->profileMedia($tenantId, $ownerId)]);
    }

    public function bindProfileMedia(Request $request, string $kind, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId] = $this->userContext($request, $accounts);
        $validated = $request->validate(['asset_id' => ['required', 'integer', 'min:1']]);
        return response()->json(['profile_media' => $media->bindProfileMedia($tenantId, $ownerId, $kind, (int) $validated['asset_id'])]);
    }

    public function preview(Request $request, string $library, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): \\Symfony\\Component\\HttpFoundation\\Response
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $preview = $media->preview($tenantId, $type, $ownerId, $assetId);
        return response($preview['bytes'], 200, [
            'Content-Type' => $preview['mime_type'],
            'Cache-Control' => 'private, max-age=60',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function updateAlt(Request $request, string $library, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $validated = $request->validate(['alt' => ['nullable', 'string', 'max:2000']]);
        return response()->json(['asset' => $media->updateAlt($tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId, $assetId, $validated['alt'] ?? null)]);
    }

    public function bulk(Request $request, string $library, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $validated = $request->validate([
            'action' => ['required', 'in:trash'],
            'asset_ids' => ['required', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $count = $media->bulkTrash($tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId, $validated['asset_ids']);
        abort_if($count !== count($validated['asset_ids']), 404, 'One or more assets were not found in this library.');
        return response()->json(['affected' => $count]);
    }

    public function newVersion(Request $request, string $library, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.config('media.limits.max_file_size_kb', 51200), 'mimetypes:'.implode(',', config('media.limits.allowed_mimes', []))],
        ]);
        return response()->json(['asset' => $media->saveNewVersion($tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId, $assetId, $validated['file'])], 200);
    }

    public function folders(Request $request, string $library, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);

        return response()->json(['folders' => $media->folders($tenantId, $type, $ownerId)]);
    }

    public function createFolder(Request $request, string $library, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:180'],
            'parent_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json(['folder' => $media->createFolder(
            $tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId,
            $validated['name'], $validated['parent_id'] ?? null,
        )], 201);
    }

    public function destroy(Request $request, string $library, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $media->moveToTrash($tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId, $assetId);

        return response()->json(['deleted' => true]);
    }

    public function restore(Request $request, string $library, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId, $ownerId, $type] = $this->context($request, $library, $accounts);
        $media->restore($tenantId, (int) $request->user()->getAuthIdentifier(), $type, $ownerId, $assetId);

        return response()->json(['restored' => true]);
    }

    /** @return array{string, int|null, LibraryType} */
    private function context(Request $request, string $library, CurrentAccount $accounts): array
    {
        $type = LibraryType::tryFrom($library);
        abort_if($type === null, 404, 'Media library not found.');
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $userId = (int) $request->user()->getAuthIdentifier();

        return [(string) $account->tenant_id, $type === LibraryType::USER ? $userId : null, $type];
    }
}
