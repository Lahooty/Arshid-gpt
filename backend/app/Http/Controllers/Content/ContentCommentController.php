<?php

declare(strict_types=1);

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Content\Application\Comment\CreateContentComment;
use Modules\Content\Application\Comment\DeleteContentComment;
use Modules\Content\Application\Comment\GetContentCommentModerationHistory;
use Modules\Content\Application\Comment\GetContentComments;
use Modules\Content\Application\Comment\ReviewContentComment;
use Modules\Content\Application\Comment\UpdateContentComment;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\Capability;

final class ContentCommentController extends Controller
{
    public function index(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, GetContentComments $comments): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        $pageExists = DB::table('content_pages')
            ->where('id', $pageId)->whereNull('deleted_at')->exists();
        abort_unless($pageExists, 404, 'Page not found.');

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $result = $comments->forPage($installationKey, $pageId, (int) ($validated['page'] ?? 1), (int) ($validated['per_page'] ?? 50));

        return response()->json(['comments' => $result['items'], 'pagination' => $result['pagination']]);
    }

    public function store(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, CreateContentComment $create): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:5000'],
            'parent_comment_id' => ['nullable', 'integer', 'min:1'],
            'attachment_asset_ids' => ['sometimes', 'array', 'max:5'],
            'attachment_asset_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        $comment = $create->execute(
            $installationKey,
            $pageId,
            (int) $request->user()->getAuthIdentifier(),
            $validated['body'],
            isset($validated['parent_comment_id']) ? (int) $validated['parent_comment_id'] : null,
            array_map('intval', $validated['attachment_asset_ids'] ?? []),
        );

        return response()->json(['comment' => $comment], 201);
    }

    public function update(Request $request, int $commentId, CurrentAccount $accounts, SelectSiteType $siteTypes, UpdateContentComment $update): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:5000'],
            'attachment_asset_ids' => ['sometimes', 'array', 'max:5'],
            'attachment_asset_ids.*' => ['integer', 'min:1', 'distinct'],
        ]);
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        return response()->json(['comment' => $update->execute(
            $installationKey,
            $commentId,
            (int) $request->user()->getAuthIdentifier(),
            $validated['body'],
            array_key_exists('attachment_asset_ids', $validated) ? array_map('intval', $validated['attachment_asset_ids']) : null,
        )]);
    }

    public function review(Request $request, int $commentId, CurrentAccount $accounts, SelectSiteType $siteTypes, ReviewContentComment $review): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approve,reject'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        return response()->json(['review' => $review->execute(
            $installationKey,
            $commentId,
            (int) $request->user()->getAuthIdentifier(),
            $validated['decision'],
            $validated['note'] ?? null,
        )]);
    }

    public function history(Request $request, int $commentId, CurrentAccount $accounts, SelectSiteType $siteTypes, GetContentCommentModerationHistory $history): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        $items = $history->execute($installationKey, $commentId);
        abort_if($items === null, 404, 'Comment not found.');

        return response()->json(['history' => $items]);
    }

    public function destroy(Request $request, int $commentId, CurrentAccount $accounts, SelectSiteType $siteTypes, DeleteContentComment $delete): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        abort_unless($delete->execute($installationKey, $commentId, (int) $request->user()->getAuthIdentifier()), 404, 'Comment not found.');

        return response()->json(['deleted' => true]);
    }

    private function installationKey(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->installationKey;
    }

    private function ensurePagesEnabled(string $installationKey, SelectSiteType $siteTypes): void
    {
        $profile = $siteTypes->current($installationKey);
        abort_unless($profile !== null && $profile->has(Capability::PAGES), 409, 'Pages are not enabled for this site.');
    }
}
