<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;
use Modules\Asset\Integration\Contracts\ContentCommentMediaUsageManager;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;

final readonly class DeleteContentComment
{
    public function __construct(
        private ContentCommentMediaUsageManager $mediaUsages,
        private UserIdentityLookup $users,
    ) {}

    public function execute(string $tenantId, int $commentId, int $actorUserId): bool
    {
        return DB::transaction(function () use ($commentId, $actorUserId): bool {
            $comment = DB::table('content_comments')
                ->where('id', $commentId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();
            if ($comment === null) {
                return false;
            }

            $actorName = $this->users->findName($actorUserId);
            $children = DB::table('content_comments')
                ->where('parent_comment_id', $commentId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->get();

            foreach ($children as $child) {
                DB::table('content_comment_moderation_history')->insert([
                    'comment_id' => (int) $child->id,
                    'comment_reference_id' => (int) $child->id,
                    'actor_user_id' => $actorUserId,
                    'actor_name_snapshot' => $actorName,
                    'from_status' => (string) $child->status,
                    'to_status' => 'deleted',
                    'note' => 'Parent comment deleted.',
                    'body_snapshot' => (string) $child->body,
                    'attachment_asset_ids_snapshot' => json_encode($this->mediaUsages->listCommentAssetIds((int) $child->id), JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
                $this->mediaUsages->removeComment((int) $child->id);
                DB::table('content_comments')->where('id', $child->id)->update([
                    'deleted_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('content_comment_moderation_history')->insert([
                'comment_id' => $commentId,
                'comment_reference_id' => $commentId,
                'actor_user_id' => $actorUserId,
                'actor_name_snapshot' => $actorName,
                'from_status' => (string) $comment->status,
                'to_status' => 'deleted',
                'note' => null,
                'body_snapshot' => (string) $comment->body,
                'attachment_asset_ids_snapshot' => json_encode($this->mediaUsages->listCommentAssetIds($commentId), JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            $this->mediaUsages->removeComment($commentId);
            DB::table('content_comments')->where('id', $commentId)->update([
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        });
    }
}
