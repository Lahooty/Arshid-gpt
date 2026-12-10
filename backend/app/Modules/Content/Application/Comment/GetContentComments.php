<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;
use Modules\Asset\Application\Services\SyncContentCommentMediaUsages;

final readonly class GetContentComments
{
    public function __construct(private SyncContentCommentMediaUsages $mediaUsages) {}

    /** @return list<array<string, mixed>> */
    public function forPage(string $tenantId, int $pageId): array
    {
        $rows = DB::table('content_comments as comment')
            ->leftJoin('users as author', 'author.id', '=', 'comment.author_user_id')
            ->where('comment.tenant_id', $tenantId)
            ->where('comment.content_page_reference_id', $pageId)
            ->whereNull('comment.deleted_at')
            ->orderBy('comment.created_at')
            ->orderBy('comment.id')
            ->get([
                'comment.id',
                'comment.content_page_reference_id as page_id',
                'comment.parent_comment_id',
                'comment.author_user_id',
                'comment.author_name_snapshot',
                'comment.author_username_snapshot',
                'author.status as live_author_status',
                'author.deleted_at as live_author_deleted_at',
                'comment.body',
                'comment.status',
                'comment.review_note',
                'comment.reviewed_by_user_id',
                'comment.reviewed_at',
                'comment.created_at',
                'comment.updated_at',
            ])
            ->all();
        $assets = $this->mediaUsages->listCommentAssetIdsForComments($tenantId, array_map(static fn (object $row): int => (int) $row->id, $rows));

        return array_map(fn (object $row): array => $this->serialize($row, $assets[(int) $row->id] ?? []), $rows);
    }

    /** @return array<string, mixed>|null */
    public function find(string $tenantId, int $commentId): ?array
    {
        $row = DB::table('content_comments as comment')
            ->leftJoin('users as author', 'author.id', '=', 'comment.author_user_id')
            ->where('comment.tenant_id', $tenantId)
            ->where('comment.id', $commentId)
            ->whereNull('comment.deleted_at')
            ->first([
                'comment.id',
                'comment.content_page_reference_id as page_id',
                'comment.parent_comment_id',
                'comment.author_user_id',
                'comment.author_name_snapshot',
                'comment.author_username_snapshot',
                'author.status as live_author_status',
                'author.deleted_at as live_author_deleted_at',
                'comment.body',
                'comment.status',
                'comment.review_note',
                'comment.reviewed_by_user_id',
                'comment.reviewed_at',
                'comment.created_at',
                'comment.updated_at',
            ]);

        return $row === null ? null : $this->serialize($row, $this->mediaUsages->listCommentAssetIds($tenantId, $commentId));
    }

    /** @return array<string, mixed> */
    private function serialize(object $row, array $attachmentAssetIds): array
    {
        $isDeletedAuthor = $row->live_author_status === 'deleted' || $row->live_author_deleted_at !== null;
        $authorName = (string) $row->author_name_snapshot;

        return [
            'id' => (int) $row->id,
            'page_id' => (int) $row->page_id,
            'parent_comment_id' => $row->parent_comment_id === null ? null : (int) $row->parent_comment_id,
            'author_user_id' => $row->author_user_id === null ? null : (int) $row->author_user_id,
            'author_name' => $authorName,
            'author_username' => $row->author_username_snapshot,
            'author_display_name' => $isDeletedAuthor ? 'Anonymous User' : $authorName,
            'author_identity_deleted' => $isDeletedAuthor,
            'body' => (string) $row->body,
            'status' => (string) $row->status,
            'review_note' => $row->review_note,
            'reviewed_by_user_id' => $row->reviewed_by_user_id === null ? null : (int) $row->reviewed_by_user_id,
            'reviewed_at' => $row->reviewed_at,
            'attachment_asset_ids' => $attachmentAssetIds,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }
}
