<?php

declare(strict_types=1);

namespace Modules\Content\Application\Comment;

use Illuminate\Support\Facades\DB;
use Modules\Asset\Integration\Contracts\ContentCommentMediaUsageManager;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;

final readonly class GetContentComments
{
    public function __construct(
        private ContentCommentMediaUsageManager $mediaUsages,
        private UserIdentityLookup $users,
    ) {}

    /** @return array{items: list<array<string, mixed>>, pagination: array{page:int,per_page:int,total:int,last_page:int}} */
    public function forPage(string $tenantId, int $pageId, int $page = 1, int $perPage = 50): array
    {
        $base = DB::table('content_comments as comment')
            ->where('comment.content_page_reference_id', $pageId)
            ->whereNull('comment.deleted_at');

        $total = (clone $base)->count();
        $rows = (clone $base)
            ->orderBy('comment.created_at')
            ->orderBy('comment.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get([
                'comment.id',
                'comment.content_page_reference_id as page_id',
                'comment.parent_comment_id',
                'comment.author_user_id',
                'comment.author_name_snapshot',
                'comment.author_username_snapshot',
                'comment.body',
                'comment.status',
                'comment.review_note',
                'comment.reviewed_by_user_id',
                'comment.reviewed_at',
                'comment.created_at',
                'comment.updated_at',
            ])
            ->all();

        $authorIds = array_values(array_unique(array_filter(array_map(
            static fn (object $row): ?int => $row->author_user_id === null ? null : (int) $row->author_user_id,
            $rows,
        ))));
        $authors = $this->users->findMany($authorIds);
        $assets = $this->mediaUsages->listCommentAssetIdsForComments(array_map(static fn (object $row): int => (int) $row->id, $rows));

        return [
            'items' => array_map(
                fn (object $row): array => $this->serialize(
                    $row,
                    $assets[(int) $row->id] ?? [],
                    $row->author_user_id === null ? null : ($authors[(int) $row->author_user_id] ?? null),
                ),
                $rows,
            ),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public function find(string $tenantId, int $commentId): ?array
    {
        $row = DB::table('content_comments as comment')
            ->where('comment.id', $commentId)
            ->whereNull('comment.deleted_at')
            ->first([
                'comment.id',
                'comment.content_page_reference_id as page_id',
                'comment.parent_comment_id',
                'comment.author_user_id',
                'comment.author_name_snapshot',
                'comment.author_username_snapshot',
                'comment.body',
                'comment.status',
                'comment.review_note',
                'comment.reviewed_by_user_id',
                'comment.reviewed_at',
                'comment.created_at',
                'comment.updated_at',
            ]);

        if ($row === null) {
            return null;
        }

        $author = $row->author_user_id === null
            ? null
            : ($this->users->findMany([(int) $row->author_user_id])[(int) $row->author_user_id] ?? null);

        return $this->serialize($row, $this->mediaUsages->listCommentAssetIds($commentId), $author);
    }

    /**
     * @param list<int> $attachmentAssetIds
     * @param array{id:int,name:string,username:string,status:string,deleted_at:string|null}|null $author
     * @return array<string, mixed>
     */
    private function serialize(object $row, array $attachmentAssetIds, ?array $author): array
    {
        $isDeletedAuthor = $row->author_user_id === null
            || $author === null
            || $author['status'] === 'deleted'
            || $author['deleted_at'] !== null;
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
