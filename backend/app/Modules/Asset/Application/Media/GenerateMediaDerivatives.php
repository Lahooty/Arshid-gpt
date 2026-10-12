<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Infrastructure\Persistence\Eloquent\MediaAssetModel;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

final class GenerateMediaDerivatives
{
    /**
     * Generate derivatives from the immutable source. Re-running this service replaces only
     * generated variants; the original object is never watermarked or recompressed.
     *
     * @return list<array{variant: string, path: string, width: int, height: int, mime_type: string}>
     */
    public function execute(MediaAssetModel $asset): array
    {
        if (! str_starts_with((string) $asset->mime_type, 'image/')) {
            return [];
        }

        $source = Storage::disk((string) $asset->disk)->get((string) $asset->storage_path);
        $manager = new ImageManager(new Driver());
        $original = $manager->read($source);
        $dimensions = $original->size();
        $width = (int) $dimensions->width();
        $height = (int) $dimensions->height();
        $asset->forceFill(['width' => $width, 'height' => $height])->save();

        $results = [];
        foreach ((array) config('media.variants', []) as $variant => $settings) {
            if (! in_array($variant, ['thumbnail', 'medium', 'large'], true)) {
                continue;
            }

            $image = $manager->read($source);
            $targetWidth = min($width, (int) ($settings['width'] ?? $width));
            $targetHeight = min($height, (int) ($settings['height'] ?? $height));
            if ($variant === 'thumbnail' && ($settings['fit'] ?? '') === 'cover') {
                $image->cover($targetWidth, $targetHeight);
            } else {
                $image->scaleDown(width: $targetWidth, height: $targetHeight);
            }

            $image = app(WatermarkRenderer::class)->apply($image, $asset, $variant);
            $encoded = $image->toWebp(quality: 84);
            $path = 'derivatives/'.$asset->tenant_id.'/'.$asset->id.'/v'.$asset->current_version.'/'.$variant.'.webp';
            Storage::disk((string) $asset->disk)->put($path, (string) $encoded);

            DB::table('media_derivatives')->updateOrInsert(
                ['media_asset_id' => $asset->id, 'asset_version' => $asset->current_version, 'variant' => $variant],
                [
                    'disk' => $asset->disk,
                    'storage_path' => $path,
                    'mime_type' => 'image/webp',
                    'width' => (int) $image->width(),
                    'height' => (int) $image->height(),
                    'checksum_sha256' => hash('sha256', (string) $encoded),
                    'created_at' => now(),
                ],
            );
            $results[] = ['variant' => $variant, 'path' => $path, 'width' => (int) $image->width(), 'height' => (int) $image->height(), 'mime_type' => 'image/webp'];
        }

        $asset->forceFill(['processing_status' => 'ready'])->save();

        return $results;
    }
}
