<?php

declare(strict_types=1);

namespace Modules\Asset\Integration\Contracts;

interface ContentCommentMediaUsageManager
{
    /** @param list<int> $assetIds */
    public function syncComment(int $commentId, array $assetIds): void;

    public function removeComment(int $commentId): void;

    /** @param list<int> $commentIds
     * @return array<int, list<int>>
     */
    public function listCommentAssetIdsForComments(array $commentIds): array;

    /** @return list<int> */
    public function listCommentAssetIds(int $commentId): array;
}
