<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use RuntimeException;

final class GenerateMediaDerivatives
{
    private const VARIANTS = [
        'thumbnail' => [320, 320],
        'medium' => [960, 960],
        'large' => [1600, 1600],
    ];

    /**
     * @param array<int, string> $storedPaths Paths are tracked by the upload transaction for rollback cleanup.
     * @param array<string, array{enabled?: bool, width?: int, height?: int, quality?: int}>|null $configuredVariants
     * @return array<string, array{width: int, height: int, path: string}>
     */
    public function execute(
        string $library,
        string $tenantId,
        int $ownerUserId,
        int $assetId,
        string $originalPath,
        string $contents,
        int $quality,
        array &$storedPaths,
        ?array $configuredVariants = null,
    ): array {
        if (! in_array($library, ['site', 'user'], true)) {
            throw new RuntimeException('Unsupported media library.');
        }

        // ImageMagick animated WebP output must not be flattened into still images.
        if (str_contains($contents, 'ANIM') && str_contains($contents, 'ANMF')) {
            return [];
        }

        $manager = new ImageManager(new Driver);
        $table = $library === 'site' ? 'site_media_derivatives' : 'user_media_derivatives';
        $directory = trim(dirname($originalPath), '.').'/derivatives';
        $created = [];
        $variants = self::VARIANTS;
        if ($configuredVariants !== null) {
            $variants = [];
            $variantMap = [
                'product_main' => 'product_main',
                'large' => 'full',
                'medium' => 'medium',
                'small' => 'small',
                'thumbnail' => 'thumbnail_grid',
                'thumbnail_list' => 'thumbnail_list',
            ];
            foreach ($variantMap as $storedName => $configName) {
                $config = $configuredVariants[$configName] ?? null;
                if (! is_array($config) || ($config['enabled'] ?? false) !== true) {
                    continue;
                }
                $width = (int) ($config['width'] ?? 0);
                $height = (int) ($config['height'] ?? 0);
                if ($width < 1 || $height < 1) {
                    continue;
                }
                $variants[$storedName] = [$width, $height, (int) ($config['quality'] ?? $quality)];
            }
        }

        foreach ($variants as $variant => $dimensions) {
            [$maxWidth, $maxHeight] = $dimensions;
            $variantQuality = (int) ($dimensions[2] ?? $quality);
            $image = $manager->read($contents)->scaleDown(
                width: $maxWidth,
                height: $maxHeight,
            );

            $width = $image->width();
            $height = $image->height();

            // Avoid storing a derivative that is identical in dimensions to the canonical image.
            if ($width === $this->sourceWidth($contents) && $height === $this->sourceHeight($contents)) {
                continue;
            }

            $output = $image->toWebp($variantQuality)->toString();
            if ($output === '' || substr($output, 0, 4) !== 'RIFF' || substr($output, 8, 4) !== 'WEBP') {
                throw new RuntimeException('Responsive media derivative could not be encoded as WebP.');
            }

            $path = $directory.'/'.$variant.'/'.Str::random(40).'.webp';
            // Track before writing so a partial failed write is removed by the upload rollback.
            $storedPaths[] = $path;
            if (! Storage::disk('media_private')->put($path, $output)) {
                throw new RuntimeException('Responsive media derivative could not be stored.');
            }

            $attributes = [
                'tenant_id' => $tenantId,
                'asset_id' => $assetId,
                'version_id' => null,
                'variant' => $variant,
                'mime_type' => 'image/webp',
                'width' => $width,
                'height' => $height,
                'storage_disk' => 'media_private',
                'storage_path' => $path,
                'checksum_sha256' => hash('sha256', $output),
                'watermark_preset_key' => null,
                'status' => 'ready',
                'created_at' => now(),
            ];

            if ($library === 'user') {
                $attributes['owner_user_id'] = $ownerUserId;
            }

            DB::table($table)->insert($attributes);
            $created[$variant] = ['width' => $width, 'height' => $height, 'path' => $path];
        }

        return $created;
    }

    private function sourceWidth(string $contents): int
    {
        $size = getimagesizefromstring($contents);

        return is_array($size) ? (int) $size[0] : 0;
    }

    private function sourceHeight(string $contents): int
    {
        $size = getimagesizefromstring($contents);

        return is_array($size) ? (int) $size[1] : 0;
    }
}
