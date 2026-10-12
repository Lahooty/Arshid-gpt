<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Asset\Application\Media\MediaLibraryService;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Identity\Application\Account\CurrentAccount;

final class SiteMediaController extends AbstractMediaController
{
    protected function libraryType(): LibraryType
    {
        return LibraryType::SITE;
    }

    public function updateUsageAlt(Request $request, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'asset_id' => ['required', 'integer', 'min:1'],
            'content_type' => ['required', 'string', 'max:100'],
            'content_id' => ['required', 'string', 'max:100'],
            'usage_key' => ['sometimes', 'string', 'max:100'],
            'alt' => ['nullable', 'string', 'max:2000'],
        ]);
        return response()->json(['usage' => $media->saveAltUsage($tenantId, (int) $request->user()->getAuthIdentifier(), (int) $validated['asset_id'], $validated['content_type'], $validated['content_id'], $validated['usage_key'] ?? 'body', $validated['alt'] ?? null)]);
    }
}
