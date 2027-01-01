<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Asset\Application\Services\MediaUsageAltService;
use Modules\Identity\Application\Account\CurrentAccount;

final class MediaUsageController extends AbstractMediaLibraryController
{
    public function usageHistory(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        MediaUsageAltService $altText,
    ): JsonResponse {
        $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);

        return response()->json($altText->history((int) $assetId));
    }

    public function saveUsageAlt(
        Request $request,
        string $library,
        int|string $assetId,
        CurrentAccount $accounts,
        MediaUsageAltService $altText,
    ): JsonResponse {
        $userId = $this->identity($request, $accounts);
        abort_unless($this->library($library) === 'site', 404);
        $validated = $request->validate([
            'content_type' => ['required', 'string', 'in:content_page'],
            'content_id' => ['required', 'integer', 'min:1'],
            'usage_key' => ['sometimes', 'string', 'max:100'],
            'alt_mode' => ['required', 'string', 'in:previous,h1,manual'],
            'previous_usage_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'alt' => ['required_if:alt_mode,manual', 'nullable', 'string', 'max:2000'],
        ]);

        return response()->json(['usage' => $altText->save(
            $userId,
            (int) $assetId,
            $validated['content_type'],
            (int) $validated['content_id'],
            (string) ($validated['usage_key'] ?? 'body'),
            $validated['alt_mode'],
            isset($validated['previous_usage_id']) ? (int) $validated['previous_usage_id'] : null,
            isset($validated['alt']) ? (string) $validated['alt'] : null,
            $request->attributes->get('request_id'))]);
    }
}
