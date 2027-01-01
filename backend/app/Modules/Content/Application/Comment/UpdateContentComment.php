<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;
use Modules\Asset\Integration\Contracts\ContentCommentMediaUsageManager;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;

final readonly class UpdateContentComment
{
    public function __construct(
        private ContentCommentMediaUsageManager $mediaUsages,
        private UserIdentityLookup $users,
    ) {}

    /**
     * @param list<int> $attachmentAssetIds
     * @return array<string, mixed>
     */
    public function execute(string $tenantId, int $commentId, int $actorUserId, string $body, ?array $attachmentAssetIds): array
    {
        return DB::transaction(function () use ($commentId, $actorUserId, $body, $attachmentAssetIds): array {
            $comment = DB::table('content_comments')

                ->where('id', $commentId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            abort_if($comment === null, 404, 'Comment not found.');
            abort_unless((int) $comment->author_user_id === $actorUserId, 403, 'Only the original author can edit this comment.');
            abort_if($comment->status === 'waiting', 409, 'A comment waiting for review cannot be edited.');
            $normalizedBody = trim($body);
            abort_if($normalizedBody === '', 422, 'Comment body cannot be empty.');

            $actorName = $this->users->findName($actorUserId);
            $fromStatus = (string) $comment->status;
            $previousAttachmentIds = $this->mediaUsages->listCommentAssetIds($commentId);
            DB::table('content_comments')->where('id', $commentId)->update([
                'body' => $normalizedBody,
                'status' => 'waiting',
                'review_note' => null,
                'reviewed_by_user_id' => null,
                'reviewed_at' => null,
                'updated_at' => now(),
            ]);
            if ($attachmentAssetIds !== null) {
                $this->mediaUsages->syncComment($commentId, $attachmentAssetIds);
            }
            DB::table('content_comment_moderation_history')->insert([
                'comment_id' => $commentId,
                'comment_reference_id' => $commentId,
                'actor_user_id' => $actorUserId,
                'actor_name_snapshot' => $actorName,
                'from_status' => $fromStatus,
                'to_status' => 'waiting',
                'note' => $comment->review_note,
                'body_snapshot' => (string) $comment->body,
                'attachment_asset_ids_snapshot' => json_encode($previousAttachmentIds, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return [
                'comment_id' => $commentId,
                'status' => 'waiting',
                'review_note' => null,
            ];
        });
    }
}
