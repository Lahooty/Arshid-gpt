<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;
use Modules\Asset\Integration\Contracts\ContentCommentMediaUsageManager;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;

final readonly class ReviewContentComment
{
    public function __construct(
        private ContentCommentMediaUsageManager $mediaUsages,
        private UserIdentityLookup $users,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $tenantId, int $commentId, int $actorUserId, string $decision, ?string $note): array
    {
        return DB::transaction(function () use ($commentId, $actorUserId, $decision, $note): array {
            $comment = DB::table('content_comments')
                ->where('id', $commentId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            abort_if($comment === null, 404, 'Comment not found.');
            abort_unless($comment->status === 'waiting', 409, 'Only comments waiting for review can be reviewed.');
            abort_unless(in_array($decision, ['approve', 'reject'], true), 422, 'Invalid review decision.');
            if ($decision === 'reject') {
                abort_if(trim((string) $note) === '', 422, 'A rejection reason is required.');
            }

            $normalizedNote = $note === null ? null : trim($note);
            $status = $decision === 'approve' ? 'published' : 'rejected';
            $actorName = $this->users->findName($actorUserId);
            $now = now();

            DB::table('content_comments')->where('id', $commentId)->update([
                'status' => $status,
                'review_note' => $normalizedNote,
                'reviewed_by_user_id' => $actorUserId,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('content_comment_moderation_history')->insert([
                'comment_id' => $commentId,
                'comment_reference_id' => $commentId,
                'actor_user_id' => $actorUserId,
                'actor_name_snapshot' => $actorName,
                'from_status' => 'waiting',
                'to_status' => $status,
                'note' => $normalizedNote,
                'body_snapshot' => (string) $comment->body,
                'attachment_asset_ids_snapshot' => json_encode($this->mediaUsages->listCommentAssetIds($commentId), JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);

            return [
                'comment_id' => $commentId,
                'status' => $status,
                'review_note' => $normalizedNote,
                'reviewed_at' => $now->toISOString(),
            ];
        });
    }
}
