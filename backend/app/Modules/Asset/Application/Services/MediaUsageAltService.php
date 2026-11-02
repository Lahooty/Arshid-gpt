<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaUsage;
use Modules\Content\Application\Page\ContentPageRepository;

final class MediaUsageAltService
{
    public function __construct(private readonly ContentPageRepository $pages) {}

    /** @return array{asset_id: int, reused: bool, usages: list<array<string, mixed>>, previous_alt: string|null} */
    public function history(string $tenantId, int $assetId): array
    {
        abort_unless(SiteMediaAsset::query()->forTenant($tenantId)->whereKey($assetId)->exists(), 404, 'Site media asset not found.');

        $usages = SiteMediaUsage::query()
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $pagesById = [];
        foreach ($this->pages->listForTenant($tenantId) as $page) {
            if ($page->id !== null) {
                $pagesById[(string) $page->id] = $page;
            }
        }

        $items = $usages->map(static function (SiteMediaUsage $usage) use ($pagesById): array {
            $page = $usage->content_type === 'content_page'
                ? ($pagesById[(string) $usage->content_id] ?? null)
                : null;

            return [
                'id' => (int) $usage->id,
                'content_type' => (string) $usage->content_type,
                'content_id' => (string) $usage->content_id,
                'content_title' => $page?->title,
                'content_slug' => $page?->slug,
                'content_path' => $page === null ? null : '/'.$page->slug,
                'usage_key' => (string) $usage->usage_key,
                'alt' => (bool) $usage->alt_override_set && trim((string) $usage->alt_override) !== ''
                    ? trim((string) $usage->alt_override)
                    : null,
                'updated_at' => $usage->updated_at?->toISOString(),
            ];
        })->all();

        $previousAlt = null;
        foreach ($items as $item) {
            if (is_string($item['alt']) && $item['alt'] !== '') {
                $previousAlt = $item['alt'];
                break;
            }
        }

        return [
            'asset_id' => $assetId,
            'reused' => $items !== [],
            'usages' => $items,
            'previous_alt' => $previousAlt,
        ];
    }

    /** @return array<string, mixed> */
    public function save(
        string $tenantId,
        int $actorId,
        int $assetId,
        string $contentType,
        int $contentId,
        string $usageKey,
        string $altMode,
        ?int $previousUsageId,
        ?string $manualAlt,
        ?string $requestId,
    ): array {
        abort_unless($contentType === 'content_page', 422, 'Unsupported media usage content type.');
        abort_unless(SiteMediaAsset::query()->forTenant($tenantId)->whereKey($assetId)->exists(), 404, 'Site media asset not found.');

        $page = $this->pages->findForTenant($tenantId, $contentId);
        abort_if($page === null, 404, 'Content page not found.');

        $alt = match ($altMode) {
            'h1' => trim($page->title),
            'manual' => trim((string) $manualAlt),
            'previous' => $this->previousAlt($tenantId, $assetId, $contentType, (string) $contentId, $usageKey, $previousUsageId),
            default => '',
        };

        abort_if($alt === '', 422, 'Alt text is required.');
        abort_if(mb_strlen($alt) > 2000, 422, 'Alt text exceeds the maximum length.');

        return DB::transaction(function () use (
            $tenantId,
            $actorId,
            $assetId,
            $contentType,
            $contentId,
            $usageKey,
            $altMode,
            $alt,
            $requestId,
        ): array {
            $asset = SiteMediaAsset::query()->forTenant($tenantId)->lockForUpdate()->find($assetId);
            abort_unless($asset !== null, 404, 'Site media asset not found.');

            $usage = SiteMediaUsage::query()->updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'asset_id' => $assetId,
                    'content_type' => $contentType,
                    'content_id' => (string) $contentId,
                    'usage_key' => $usageKey,
                ],
                [
                    'alt_override' => $alt,
                    'alt_override_set' => true,
                ],
            );

            DB::table('site_media_audit_events')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => $actorId,
                'asset_id' => $assetId,
                'action' => 'asset.alt_usage_updated',
                'request_id' => $requestId,
                'metadata' => json_encode([
                    'content_type' => $contentType,
                    'content_id' => (string) $contentId,
                    'usage_key' => $usageKey,
                    'alt_mode' => $altMode,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return [
                'id' => (int) $usage->id,
                'asset_id' => $assetId,
                'content_type' => $contentType,
                'content_id' => (string) $contentId,
                'usage_key' => $usageKey,
                'alt' => trim((string) $usage->alt_override),
                'alt_mode' => $altMode,
                'updated_at' => $usage->updated_at?->toISOString(),
            ];
        });
    }

    private function previousAlt(
        string $tenantId,
        int $assetId,
        string $contentType,
        string $contentId,
        string $usageKey,
        ?int $previousUsageId,
    ): string {
        $query = SiteMediaUsage::query()
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->where('alt_override_set', true)
            ->whereNotNull('alt_override')
            ->where('alt_override', '<>', '')
            ->where(function ($builder) use ($contentType, $contentId, $usageKey): void {
                $builder->where('content_type', '<>', $contentType)
                    ->orWhere('content_id', '<>', $contentId)
                    ->orWhere('usage_key', '<>', $usageKey);
            });

        if ($previousUsageId !== null) {
            $query->whereKey($previousUsageId);
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('id');
        }

        $previous = $query->first();
        abort_if($previous === null, 422, 'No reusable Alt text exists for this image.');

        return trim((string) $previous->alt_override);
    }
}
