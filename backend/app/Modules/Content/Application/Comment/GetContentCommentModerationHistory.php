<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;

final readonly class GetContentCommentModerationHistory
{
    /** @return list<array<string, mixed>>|null */
    public function execute(string $tenantId, int $commentId): ?array
    {
        $exists = DB::table('content_comments')
            ->where('tenant_id', $tenantId)
            ->where('id', $commentId)
            ->exists();
        if (! $exists) {
            return null;
        }

        return DB::table('content_comment_moderation_history')
            ->where('tenant_id', $tenantId)
            ->where('comment_reference_id', $commentId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'actor_user_id', 'actor_name_snapshot', 'from_status', 'to_status', 'note', 'body_snapshot', 'attachment_asset_ids_snapshot', 'created_at'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'actor_user_id' => $row->actor_user_id === null ? null : (int) $row->actor_user_id,
                'actor_name' => $row->actor_name_snapshot,
                'from_status' => $row->from_status,
                'to_status' => (string) $row->to_status,
                'note' => $row->note,
                'body_snapshot' => $row->body_snapshot,
                'attachment_asset_ids_snapshot' => is_array($decoded = json_decode((string) $row->attachment_asset_ids_snapshot, true)) ? array_map('intval', $decoded) : [],
                'created_at' => (string) $row->created_at,
            ])
            ->all();
    }
}
