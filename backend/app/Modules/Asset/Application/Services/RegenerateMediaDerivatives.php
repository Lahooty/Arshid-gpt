<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class RegenerateMediaDerivatives
{
    private const DEFAULT_VARIANTS = [
        'full' => ['enabled' => true, 'width' => 2400, 'height' => 2400, 'quality' => 88],
        'medium' => ['enabled' => true, 'width' => 960, 'height' => 960, 'quality' => 82],
        'small' => ['enabled' => true, 'width' => 480, 'height' => 480, 'quality' => 78],
        'thumbnail_grid' => ['enabled' => true, 'width' => 320, 'height' => 320],
        'thumbnail_list' => ['enabled' => true, 'width' => 96, 'height' => 96],
    ];

    private const VARIANT_MAP = [
        'product_main' => 'product_main',
        'large' => 'full',
        'medium' => 'medium',
        'small' => 'small',
        'thumbnail' => 'thumbnail_grid',
        'thumbnail_list' => 'thumbnail_list',
    ];

    /** @var array<string, array<string, mixed>|null> */
    private array $policyCache = [];

    /**
     * @return array{status: string, reason: string, variants?: array<string, array{enabled: bool, width: int, height: int, quality?: int}>}
     */
    public function assess(string $library, object $asset): array
    {
        if (! in_array($library, ['site', 'user'], true)) {
            throw new RuntimeException('Unsupported media library.');
        }

        if (! str_starts_with((string) ($asset->mime_type ?? ''), 'image/')) {
            return ['status' => 'skipped', 'reason' => 'not_image'];
        }

        if (($asset->processing_status ?? null) !== 'ready' || ($asset->deleted_at ?? null) !== null) {
            return ['status' => 'skipped', 'reason' => 'asset_not_active'];
        }

        $policy = $this->imagePolicy($library, (string) $asset->tenant_id);
        if ($policy === null) {
            return ['status' => 'skipped', 'reason' => 'derivatives_disabled'];
        }

        $variants = $this->configuredVariants($policy);
        if ($variants === []) {
            return ['status' => 'skipped', 'reason' => 'no_enabled_variants'];
        }

        $sourceWidth = (int) ($asset->width ?? 0);
        $sourceHeight = (int) ($asset->height ?? 0);
        if ($sourceWidth < 1 || $sourceHeight < 1) {
            return ['status' => 'failed', 'reason' => 'source_dimensions_missing'];
        }

        $expected = [];
        foreach (self::VARIANT_MAP as $storedName => $configName) {
            $config = $variants[$configName] ?? null;
            if (! is_array($config) || $config['enabled'] !== true) {
                continue;
            }

            $width = (int) $config['width'];
            $height = (int) $config['height'];
            if ($width < 1 || $height < 1) {
                continue;
            }

            $scale = min(1, $width / $sourceWidth, $height / $sourceHeight);
            $expectedWidth = (int) round($sourceWidth * $scale);
            $expectedHeight = (int) round($sourceHeight * $scale);
            if ($expectedWidth === $sourceWidth && $expectedHeight === $sourceHeight) {
                continue;
            }

            $expected[$storedName] = ['width' => $expectedWidth, 'height' => $expectedHeight];
        }

        $table = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $query = DB::table($table)
            ->where('tenant_id', (string) $asset->tenant_id)
            ->where('asset_id', (int) $asset->id)
            ->whereNull('version_id')
            ->whereNull('watermark_preset_key');

        if ($library === 'user') {
            $query->where('owner_user_id', (int) $asset->owner_user_id);
        }

        $existing = $query->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('variant');
        if ($existing->count() !== count($expected)) {
            return ['status' => 'needs_regeneration', 'reason' => 'variant_set_changed', 'variants' => $variants];
        }

        foreach ($expected as $variant => $dimensions) {
            $row = $existing->get($variant)?->first();
            if ($row === null
                || (int) $row->width !== $dimensions['width']
                || (int) $row->height !== $dimensions['height']
                || (string) $row->mime_type !== 'image/webp'
                || (string) $row->status !== 'ready'
                || ! $this->storedDerivativeIsValid($row)) {
                return ['status' => 'needs_regeneration', 'reason' => 'derivative_outdated', 'variants' => $variants];
            }
        }

        return ['status' => 'current', 'reason' => 'already_current'];
    }

    /**
     * @return array{status: string, reason: string, generated: int}
     */
    public function regenerate(string $library, object $asset): array
    {
        $assessment = $this->assess($library, $asset);
        if ($assessment['status'] !== 'needs_regeneration') {
            return ['status' => $assessment['status'], 'reason' => $assessment['reason'], 'generated' => 0];
        }

        $sourceDisk = (string) ($asset->storage_disk ?? 'media_private');
        $sourcePath = (string) ($asset->original_path ?? '');
        if ($sourcePath === '' || ! Storage::disk($sourceDisk)->exists($sourcePath)) {
            throw new RuntimeException('Canonical image source is missing.');
        }

        $contents = Storage::disk($sourceDisk)->get($sourcePath);
        if (! is_string($contents) || $contents === '') {
            throw new RuntimeException('Canonical image source could not be read.');
        }

        $checksum = (string) ($asset->checksum_sha256 ?? '');
        if ($checksum === '' || ! hash_equals($checksum, hash('sha256', $contents))) {
            throw new RuntimeException('Canonical image source checksum verification failed.');
        }

        $dimensions = @getimagesizefromstring($contents);
        if (! is_array($dimensions) || (int) $dimensions[0] < 1 || (int) $dimensions[1] < 1) {
            throw new RuntimeException('Canonical image source is not a readable raster image.');
        }

        // Animated WebP must not be flattened into still derivatives.
        if (str_contains($contents, 'ANIM') && str_contains($contents, 'ANMF')) {
            return ['status' => 'skipped', 'reason' => 'animated_image', 'generated' => 0];
        }

        $table = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $assetTable = $library === 'site' ? 'site_media_assets' : 'user_media_assets';
        $auditTable = $library === 'site' ? 'site_media_audit_events' : 'user_media_audit_events';
        $variants = $assessment['variants'] ?? null;
        if (! is_array($variants)) {
            throw new RuntimeException('The active image derivative policy could not be resolved.');
        }

        $oldRows = collect();
        $storedPaths = [];
        $generated = [];

        try {
            DB::transaction(function () use (
                $library,
                $asset,
                $sourcePath,
                $checksum,
                $contents,
                $variants,
                $table,
                $assetTable,
                $auditTable,
                &$oldRows,
                &$storedPaths,
                &$generated,
            ): void {
                $assetQuery = DB::table($assetTable)
                    ->where('tenant_id', (string) $asset->tenant_id)
                    ->where('id', (int) $asset->id)
                    ->where('processing_status', 'ready')
                    ->whereNull('deleted_at')
                    ->lockForUpdate();

                if ($library === 'user') {
                    $assetQuery->where('owner_user_id', (int) $asset->owner_user_id);
                }

                $lockedAsset = $assetQuery->first();
                if ($lockedAsset === null
                    || (string) $lockedAsset->original_path !== $sourcePath
                    || ! hash_equals((string) $lockedAsset->checksum_sha256, $checksum)) {
                    throw new RuntimeException('The image asset changed during regeneration; rerun the command.');
                }

                $oldQuery = DB::table($table)
                    ->where('tenant_id', (string) $lockedAsset->tenant_id)
                    ->where('asset_id', (int) $lockedAsset->id)
                    ->whereNull('version_id')
                    ->whereNull('watermark_preset_key');

                if ($library === 'user') {
                    $oldQuery->where('owner_user_id', (int) $lockedAsset->owner_user_id);
                }

                $oldRows = $oldQuery->get();
                $oldIds = $oldRows->pluck('id')->all();

                $generated = app(GenerateMediaDerivatives::class)->execute(
                    $library,
                    (string) $lockedAsset->tenant_id,
                    $library === 'user' ? (int) $lockedAsset->owner_user_id : 0,
                    (int) $lockedAsset->id,
                    (string) $lockedAsset->original_path,
                    $contents,
                    82,
                    $storedPaths,
                    $variants,
                );

                if ($oldIds !== []) {
                    DB::table($table)->whereIn('id', $oldIds)->delete();
                }

                $audit = [
                    'tenant_id' => (string) $lockedAsset->tenant_id,
                    'actor_user_id' => null,
                    'asset_id' => (int) $lockedAsset->id,
                    'action' => 'asset.derivatives_regenerated',
                    'request_id' => null,
                    'metadata' => json_encode([
                        'library' => $library,
                        'generated_variants' => array_keys($generated),
                        'removed_derivative_ids' => $oldIds,
                        'source_checksum_sha256' => (string) $lockedAsset->checksum_sha256,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ];

                if ($library === 'user') {
                    $audit['owner_user_id'] = (int) $lockedAsset->owner_user_id;
                }

                DB::table($auditTable)->insert($audit);
            });
        } catch (Throwable $exception) {
            foreach (array_unique($storedPaths) as $path) {
                try {
                    Storage::disk('media_private')->delete($path);
                } catch (Throwable) {
                    // Preserve the original processing exception; orphan cleanup can be reconciled separately.
                }
            }

            throw $exception;
        }

        foreach ($oldRows as $oldRow) {
            try {
                $deleted = Storage::disk((string) $oldRow->storage_disk)->delete((string) $oldRow->storage_path);
                if (! $deleted) {
                    Log::warning('Old media derivative cleanup failed after successful regeneration.', [
                        'asset_id' => (int) $asset->id,
                        'derivative_id' => (int) $oldRow->id,
                    ]);
                }
            } catch (Throwable $exception) {
                Log::warning('Old media derivative cleanup failed after successful regeneration.', [
                    'asset_id' => (int) $asset->id,
                    'derivative_id' => (int) $oldRow->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return ['status' => 'regenerated', 'reason' => 'policy_mismatch', 'generated' => count($generated)];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function imagePolicy(string $library, string $tenantId): ?array
    {
        $cacheKey = $library.':'.$tenantId;
        if (array_key_exists($cacheKey, $this->policyCache)) {
            return $this->policyCache[$cacheKey];
        }

        $settingsTable = $library === 'site' ? 'site_media_processing_settings' : 'user_media_processing_settings';
        $row = DB::table($settingsTable)->where('tenant_id', $tenantId)->first();
        if ($row === null) {
            return $this->policyCache[$cacheKey] = [
                'enabled' => true,
                'processing' => [
                    'enabled' => true,
                    'derivatives' => ['enabled' => true, 'variants' => self::DEFAULT_VARIANTS],
                ],
            ];
        }

        $configuration = json_decode((string) $row->configuration, true, 512, JSON_THROW_ON_ERROR);
        $policy = $configuration['media_types']['images'] ?? [];
        if (($policy['enabled'] ?? true) !== true
            || ($policy['processing']['enabled'] ?? true) !== true
            || ($policy['processing']['derivatives']['enabled'] ?? true) !== true) {
            return $this->policyCache[$tenantId] = null;
        }

        return $this->policyCache[$tenantId] = $policy;
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, array{enabled: bool, width: int, height: int, quality?: int}>
     */
    private function configuredVariants(array $policy): array
    {
        $variants = $policy['processing']['derivatives']['variants'] ?? null;
        if (! is_array($variants)) {
            $variants = self::DEFAULT_VARIANTS;
        }

        return $variants;
    }

    private function storedDerivativeIsValid(object $derivative): bool
    {
        $disk = (string) ($derivative->storage_disk ?? '');
        $path = (string) ($derivative->storage_path ?? '');
        $checksum = (string) ($derivative->checksum_sha256 ?? '');
        if ($disk === '' || $path === '' || $checksum === '' || ! Storage::disk($disk)->exists($path)) {
            return false;
        }

        try {
            $contents = Storage::disk($disk)->get($path);

            return is_string($contents) && hash_equals($checksum, hash('sha256', $contents));
        } catch (Throwable) {
            return false;
        }
    }
}
