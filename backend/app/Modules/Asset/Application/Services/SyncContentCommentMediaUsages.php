<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Asset\Integration\Contracts\ContentCommentMediaUsageManager;

final class SyncContentCommentMediaUsages implements ContentCommentMediaUsageManager
{
    /** @param list<int> $assetIds */
    public function syncComment(int $commentId, array $assetIds): void
    {
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (count($assetIds) > 5 || array_filter($assetIds, static fn (int $id): bool => $id < 1) !== []) {
            throw ValidationException::withMessages(['attachment_asset_ids' => 'حداکثر پنج رسانه معتبر قابل پیوست است.']);
        }

        if ($assetIds !== []) {
            $available = DB::table('site_media_assets')
                ->whereNull('deleted_at')
                ->where('processing_status', '<>', 'transfer_pending')
                ->whereIn('id', $assetIds)
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if (count($available) !== count($assetIds)) {
                throw ValidationException::withMessages([
                    'attachment_asset_ids' => 'همه فایل‌های پیوست باید در گالری همین وب‌سایت موجود و قابل استفاده باشند.',
                ]);
            }
        }

        DB::table('site_media_usages')
            ->where('content_type', 'content_comment')
            ->where('content_id', (string) $commentId)
            ->delete();

        foreach ($assetIds as $index => $assetId) {
            DB::table('site_media_usages')->insert([
                'asset_id' => $assetId,
                'content_type' => 'content_comment',
                'content_id' => (string) $commentId,
                'usage_key' => 'comment-attachment:'.$index,
                'alt_override' => null,
                'alt_override_set' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function removeComment(int $commentId): void
    {
        DB::table('site_media_usages')
            ->where('content_type', 'content_comment')
            ->where('content_id', (string) $commentId)
            ->delete();
    }

    /** @param list<int> $commentIds
     * @return array<int, list<int>>
     */
    public function listCommentAssetIdsForComments(array $commentIds): array
    {
        if ($commentIds === []) {
            return [];
        }

        $result = [];
        foreach (DB::table('site_media_usages')
            ->where('content_type', 'content_comment')
            ->whereIn('content_id', array_map('strval', $commentIds))
            ->orderBy('usage_key')
            ->get(['content_id', 'asset_id']) as $usage) {
            $result[(int) $usage->content_id][] = (int) $usage->asset_id;
        }

        return $result;
    }

    /** @return list<int> */
    public function listCommentAssetIds(int $commentId): array
    {
        return DB::table('site_media_usages')
            ->where('content_type', 'content_comment')
            ->where('content_id', (string) $commentId)
            ->orderBy('usage_key')
            ->pluck('asset_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }
}
