<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Asset\Application\Services\SyncContentCommentMediaUsages;

final readonly class CreateContentComment
{
    public function __construct(
        private GetContentComments $comments,
        private SyncContentCommentMediaUsages $mediaUsages,
    ) {}

    /** @param list<int> $attachmentAssetIds */
    public function execute(
        string $tenantId,
        int $pageId,
        int $actorUserId,
        string $body,
        ?int $parentCommentId,
        array $attachmentAssetIds,
    ): array {
        return DB::transaction(function () use ($tenantId, $pageId, $actorUserId, $body, $parentCommentId, $attachmentAssetIds): array {
            $page = DB::table('content_pages')
                ->where('tenant_id', $tenantId)
                ->where('id', $pageId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            abort_if($page === null, 404, 'Page not found.');
            abort_unless($page->status === 'published', 409, 'Comments are only available on published pages.');

            $author = DB::table('users')
                ->where('id', $actorUserId)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->first(['id', 'name', 'username']);
            abort_if($author === null, 403, 'An active identity is required to comment.');

            if ($parentCommentId !== null) {
                $parent = DB::table('content_comments')
                    ->where('tenant_id', $tenantId)
                    ->where('content_page_reference_id', $pageId)
                    ->where('id', $parentCommentId)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();
                abort_if($parent === null, 404, 'Parent comment not found.');
                abort_unless($parent->status === 'published', 409, 'Replies can only be added to published comments.');
                abort_if($parent->parent_comment_id !== null, 422, 'Replies can only be one level deep.');
            }

            $normalizedBody = trim($body);
            if ($normalizedBody === '') {
                throw ValidationException::withMessages(['body' => 'متن دیدگاه نمی‌تواند خالی باشد.']);
            }

            $commentId = (int) DB::table('content_comments')->insertGetId([
                'tenant_id' => $tenantId,
                'content_page_id' => $pageId,
                'content_page_reference_id' => $pageId,
                'page_title_snapshot' => (string) $page->title,
                'page_slug_snapshot' => (string) $page->slug,
                'parent_comment_id' => $parentCommentId,
                'author_user_id' => $actorUserId,
                'author_name_snapshot' => (string) $author->name,
                'author_username_snapshot' => (string) $author->username,
                'body' => $normalizedBody,
                'status' => 'waiting',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->mediaUsages->syncComment($tenantId, $commentId, $attachmentAssetIds);
            DB::table('content_comment_moderation_history')->insert([
                'tenant_id' => $tenantId,
                'comment_id' => $commentId,
                'comment_reference_id' => $commentId,
                'actor_user_id' => $actorUserId,
                'actor_name_snapshot' => (string) $author->name,
                'from_status' => null,
                'to_status' => 'waiting',
                'note' => null,
                'body_snapshot' => $normalizedBody,
                'attachment_asset_ids_snapshot' => json_encode($this->mediaUsages->listCommentAssetIds($tenantId, $commentId), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $this->comments->find($tenantId, $commentId) ?? abort(500, 'Comment creation failed.');
        });
    }
}
