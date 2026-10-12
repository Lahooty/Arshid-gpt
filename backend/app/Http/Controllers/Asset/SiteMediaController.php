<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Asset\Application\Media\MediaLibraryService;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Identity\Application\Account\CurrentAccount;

final class SiteMediaController extends AbstractMediaController
{
    protected function libraryType(): LibraryType
    {
        return LibraryType::SITE;
    }

    public function usageHistory(Request $request, int $assetId, CurrentAccount $accounts, MediaLibraryService $media): JsonResponse
    {
        [$tenantId] = $this->context($request, $accounts);
        return response()->json($media->altUsageHistory($tenantId, $assetId));
    }

    public function updateUsageAlt(
        Request $request,
        CurrentAccount $accounts,
        MediaLibraryService $media,
        ContentPageRepository $pages,
    ): JsonResponse {
        [$tenantId] = $this->context($request, $accounts);
        $validated = $request->validate([
            'asset_id' => ['required', 'integer', 'min:1'],
            'content_type' => ['required', 'string', 'in:content_page'],
            'content_id' => ['required', 'string', 'max:100'],
            'usage_key' => ['sometimes', 'string', 'max:100'],
            'alt_mode' => ['required', 'string', 'in:previous,h1,manual'],
            'previous_usage_id' => ['required_if:alt_mode,previous', 'nullable', 'integer', 'min:1'],
            'alt' => ['required_if:alt_mode,manual', 'nullable', 'string', 'max:2000'],
        ]);

        $pageId = filter_var($validated['content_id'], FILTER_VALIDATE_INT);
        abort_if($pageId === false || $pageId < 1, 422, 'A valid page must be selected.');
        $page = $pages->findForTenant($tenantId, $pageId);
        abort_if($page === null, 404, 'Page not found.');
        $alt = match ($validated['alt_mode']) {
            'h1' => trim($page->title),
            'manual' => trim((string) ($validated['alt'] ?? '')),
            default => null,
        };
        abort_if($validated['alt_mode'] === 'h1' && $alt === '', 422, 'The selected page H1 is empty.');
        abort_if($validated['alt_mode'] === 'manual' && $alt === '', 422, 'Alt text is required.');

        return response()->json(['usage' => $media->saveAltUsage(
            $tenantId,
            (int) $request->user()->getAuthIdentifier(),
            (int) $validated['asset_id'],
            $validated['content_type'],
            (string) $page->id,
            $validated['usage_key'] ?? 'body',
            $validated['alt_mode'],
            isset($validated['previous_usage_id']) ? (int) $validated['previous_usage_id'] : null,
            $alt,
        )]);
    }
}
