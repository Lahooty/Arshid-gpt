<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaFolder;
use Modules\Identity\Application\Account\CurrentAccount;

final class MediaFolderController extends AbstractMediaLibraryController
{
    public function folders(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $this->identity($request, $accounts);
        abort_unless($this->library($request) === 'site', 404);
        $folders = SiteMediaFolder::query()

            ->orderBy('parent_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'sort_order']);

        return response()->json(['folders' => $folders]);
    }

    public function createFolder(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $userId = $this->identity($request, $accounts);
        $library = $this->library($request);
        abort_unless($library === 'site', 404);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'context_type' => ['sometimes', 'nullable', 'in:class'],
            'context_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $parentId = $validated['parent_id'] ?? null;

        if ($parentId !== null && ! $this->folder($library, $userId, (int) $parentId)) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه والد پیدا نشد.', 404);
        }
        $name = trim($validated['name']);
        $slug = Str::slug($name).'-'.Str::lower(Str::random(6));
        $attributes = [
            'parent_id' => $parentId,
            'name' => $name,
            'slug' => $slug,
            'context_type' => $validated['context_type'] ?? null,
            'context_id' => $validated['context_id'] ?? null,
        ];

        $folder = SiteMediaFolder::query()->create($attributes);
        $this->recordAudit('site', $userId, null, (int) $folder->id, 'folder.created', $request, [
            'name' => $name,
        ]);

        return response()->json(['message' => 'پوشه با موفقیت ایجاد شد.', 'folder' => $folder], 201);
    }

    public function deleteFolder(Request $request, string $library, int|string $folderId, CurrentAccount $accounts): JsonResponse
    {
        $folderId = (int) $folderId;
        $userId = $this->identity($request, $accounts);
        $library = $this->library($library);
        abort_unless($library === 'site', 404);
        $folder = $this->folder('site', $userId, $folderId);

        if ($folder === null) {

            return $this->failure('FOLDER_NOT_FOUND', 'پوشه موردنظر پیدا نشد.', 404);
        }

        if ($folder->is_system) {

            return $this->failure('FOLDER_SYSTEM_PROTECTED', 'امکان حذف پوشه سیستمی وجود ندارد.', 409);
        }
        $hasAssets = $this->assets('site', $userId)->where('folder_id', $folderId)->exists();
        $hasChildren = SiteMediaFolder::query()->where('parent_id', $folderId)->exists();

        if ($hasAssets || $hasChildren) {

            return $this->failure('FOLDER_NOT_EMPTY', 'ابتدا فایل‌ها و زیرپوشه‌های این پوشه را تعیین تکلیف کنید.', 409);
        }
        $folder->delete();
        $this->recordAudit('site', $userId, null, $folderId, 'folder.deleted', $request, [
            'name' => $folder->name,
        ]);

        return response()->json(['message' => 'پوشه با موفقیت حذف شد.']);
    }
}
