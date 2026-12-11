<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SyncContentPageMediaUsages
{
    /** @param list<mixed> $blocks */
    public function syncContentPage(string $tenantId, int $pageId, array $blocks): void
    {
        $references = [];
        foreach ($blocks as $blockIndex => $block) {
            if (is_array($block) && is_array($block['data'] ?? null)) {
                $this->collectReferences($block['data'], (int) $blockIndex, 'data', $references);
            }
        }

        $assetIds = array_values(array_unique(array_values($references)));
        if ($assetIds !== []) {
            $availableIds = DB::table('site_media_assets')
                ->where('tenant_id', $tenantId)
                ->whereNull('deleted_at')
                ->where('processing_status', '<>', 'transfer_pending')
                ->whereIn('id', $assetIds)
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if (count($availableIds) !== count($assetIds)) {
                throw ValidationException::withMessages([
                    'blocks' => 'یکی از رسانه‌های انتخاب‌شده در کتابخانه رسانه سایت موجود یا آماده استفاده نیست.',
                ]);
            }
        }

        $existing = DB::table('site_media_usages')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'content_page')
            ->where('content_id', (string) $pageId)
            ->where('usage_key', 'like', 'content-block:%')
            ->lockForUpdate()
            ->get();

        $existingByKey = [];
        foreach ($existing as $usage) {
            $existingByKey[(string) $usage->usage_key] = $usage;
        }

        foreach ($references as $usageKey => $assetId) {
            $current = $existingByKey[$usageKey] ?? null;
            if ($current !== null && (int) $current->asset_id === $assetId) {
                unset($existingByKey[$usageKey]);

                continue;
            }

            if ($current !== null) {
                DB::table('site_media_usages')->where('id', $current->id)->delete();
                unset($existingByKey[$usageKey]);
            }

            DB::table('site_media_usages')->insert([
                'tenant_id' => $tenantId,
                'asset_id' => $assetId,
                'content_type' => 'content_page',
                'content_id' => (string) $pageId,
                'usage_key' => $usageKey,
                'alt_override' => null,
                'alt_override_set' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($existingByKey !== []) {
            DB::table('site_media_usages')->whereIn('id', array_map(
                static fn (object $usage): int => (int) $usage->id,
                array_values($existingByKey),
            ))->delete();
        }
    }

    public function removeContentPage(string $tenantId, int $pageId): void
    {
        DB::table('site_media_usages')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'content_page')
            ->where('content_id', (string) $pageId)
            ->delete();
    }

    /**
     * @param array<mixed> $value
     * @param array<string, int> $references
     */
    private function collectReferences(array $value, int $blockIndex, string $path, array &$references): void
    {
        foreach ($value as $key => $child) {
            $keyName = is_string($key) ? $key : (string) $key;
            $childPath = $path.'.'.$keyName;

            if (in_array($keyName, ['asset_id', 'media_asset_id', 'image_id'], true) && $this->validAssetId($child)) {
                $this->addReference($references, $blockIndex, $childPath, (int) $child);

                continue;
            }

            if (in_array($keyName, ['asset_ids', 'media_asset_ids', 'image_ids', 'images', 'media', 'assets'], true) && is_array($child)) {
                foreach ($child as $index => $item) {
                    if ($this->validAssetId($item)) {
                        $this->addReference($references, $blockIndex, $childPath.'.'.$index, (int) $item);
                    } elseif (is_array($item)) {
                        $this->collectReferences($item, $blockIndex, $childPath.'.'.$index, $references);
                    }
                }

                continue;
            }

            if (is_array($child)) {
                $this->collectReferences($child, $blockIndex, $childPath, $references);
            }
        }
    }

    private function validAssetId(mixed $value): bool
    {
        return (is_int($value) && $value > 0)
            || (is_string($value) && ctype_digit($value) && (int) $value > 0);
    }

    /** @param array<string, int> $references */
    private function addReference(array &$references, int $blockIndex, string $path, int $assetId): void
    {
        $references['content-block:'.$blockIndex.':'.substr(hash('sha256', $path), 0, 32)] = $assetId;
    }
}
