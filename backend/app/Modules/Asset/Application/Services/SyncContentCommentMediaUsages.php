<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SyncContentCommentMediaUsages
{
    /** @param list<int> $assetIds */
    public function syncComment(string $tenantId, int $commentId, array $assetIds): void
    {
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if (count($assetIds) > 5 || in_array(0, $assetIds, true) || in_array(-1, $assetIds, true)) {
            throw ValidationException::withMessages(['attachment_asset_ids' => 'حداکثر پنج رسانه معتبر قابل پیوست است.']);
        }

        if ($assetIds !== []) {
            $available = DB::table('site_media_assets')
                ->where('tenant_id', $tenantId)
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
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'content_comment')
            ->where('content_id', (string) $commentId)
            ->delete();

        foreach ($assetIds as $index => $assetId) {
            DB::table('site_media_usages')->insert([
                'tenant_id' => $tenantId,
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

    /** @return list<int> */
    public function listCommentAssetIds(string $tenantId, int $commentId): array
    {
        return DB::table('site_media_usages')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'content_comment')
            ->where('content_id', (string) $commentId)
            ->orderBy('usage_key')
            ->pluck('asset_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }
}
