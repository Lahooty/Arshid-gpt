<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;

final class GenerateMediaDerivatives
{
    /** @return list<array{variant: string, path: string, width: int, height: int}> */
    public function execute(SiteMediaAsset|UserMediaAsset $asset, LibraryType $library, string $tenantId, ?int $ownerId): array
    {
        if (! str_starts_with((string) $asset->mime_type, 'image/')) {
            $asset->forceFill(['processing_status' => 'ready'])->save();
            return [];
        }

        $disk = (string) $asset->storage_disk;
        $source = Storage::disk($disk)->get((string) $asset->original_path);
        $manager = new ImageManager(new Driver());
        $original = $manager->read($source);
        $width = (int) $original->width();
        $height = (int) $original->height();
        abort_if($width > (int) config('media.limits.image_max_width', 12000) || $height > (int) config('media.limits.image_max_height', 12000), 422, 'Image dimensions exceed configured limits.');
        $asset->forceFill(['width' => $width, 'height' => $height])->save();

        $versionTable = $library === LibraryType::SITE ? 'site_media_asset_versions' : 'user_media_asset_versions';
        $versionQuery = DB::table($versionTable)->where('tenant_id', $tenantId)->where('asset_id', $asset->id);
        if ($library === LibraryType::USER) $versionQuery->where('owner_user_id', $ownerId);
        $version = $versionQuery->orderByDesc('version_number')->first();
        if ($version === null) return [];

        $derivativeTable = $library === LibraryType::SITE ? 'site_media_derivatives' : 'user_media_derivatives';
        $results = [];
        foreach ((array) config('media.variants', []) as $variant => $settings) {
            if (! in_array($variant, ['thumbnail', 'medium', 'large', 'original'], true)) continue;
            $image = $manager->read($source);
            if ($variant !== 'original') {
                $targetWidth = min($width, max(1, (int) ($settings['width'] ?? $width)));
                $targetHeight = min($height, max(1, (int) ($settings['height'] ?? $height)));
                if ($variant === 'thumbnail' && ($settings['fit'] ?? '') === 'cover') $image->cover($targetWidth, $targetHeight);
                else $image->scaleDown(width: $targetWidth, height: $targetHeight);
            }
            $image = app(WatermarkRenderer::class)->apply($image, $asset, $library, (string) $variant, $ownerId);
            $encoded = $image->toWebp(quality: 84);
            $path = ($library === LibraryType::SITE ? 'site-media/'.$tenantId : 'user-media/'.$tenantId.'/'.$ownerId).'/derivatives/'.$asset->id.'/v'.$version->version_number.'/'.$variant.'.webp';
            Storage::disk($disk)->put($path, (string) $encoded);
            $identity = ['tenant_id' => $tenantId, 'asset_id' => $asset->id, 'variant' => $variant, 'version_id' => $version->id];
            $values = [
                'mime_type' => 'image/webp', 'width' => (int) $image->width(), 'height' => (int) $image->height(),
                'storage_disk' => $disk, 'storage_path' => $path, 'checksum_sha256' => hash('sha256', (string) $encoded),
                'status' => 'ready', 'watermark_preset_key' => null, 'created_at' => now(),
            ];
            if ($library === LibraryType::USER) $values['owner_user_id'] = $ownerId;
            DB::table($derivativeTable)->updateOrInsert($identity, $values);
            $results[] = ['variant' => (string) $variant, 'path' => $path, 'width' => (int) $image->width(), 'height' => (int) $image->height()];
        }

        $asset->forceFill(['processing_status' => 'ready'])->save();
        return $results;
    }
}
