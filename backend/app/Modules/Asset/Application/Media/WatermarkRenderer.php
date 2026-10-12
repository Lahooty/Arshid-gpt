<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;
use Modules\Asset\Infrastructure\Persistence\Models\UserMediaAsset;

final class WatermarkRenderer
{
    public function apply(ImageInterface $image, SiteMediaAsset|UserMediaAsset $asset, LibraryType $library, string $variant, ?int $ownerId): ImageInterface
    {
        $table = $library === LibraryType::SITE ? 'site_media_watermark_presets' : 'user_media_watermark_presets';
        $query = DB::table($table)->where('tenant_id', $asset->tenant_id);
        if ($library === LibraryType::SITE) {
            $query->where(function ($q) use ($asset): void {
                if ($asset->folder_id !== null) $q->where('folder_id', $asset->folder_id);
                $q->orWhere(function ($default): void {
                    $default->whereNull('folder_id')->where('is_default', true);
                });
            })->orderByRaw('CASE WHEN folder_id IS NULL THEN 1 ELSE 0 END');
        } else {
            $query->where(function ($q) use ($ownerId): void {
                $q->where('owner_user_id', $ownerId)->orWhere(function ($default): void {
                    $default->whereNull('owner_user_id')->where('is_default', true);
                });
            })->orderByRaw('CASE WHEN owner_user_id IS NULL THEN 1 ELSE 0 END');
        }
        $preset = $query->orderByDesc('is_default')->orderByDesc('id')->first();
        if ($preset === null) return $image;

        $config = is_array($preset->config) ? $preset->config : json_decode((string) $preset->config, true);
        if (! is_array($config)) $config = [];
        $variants = $config['variants'] ?? ['thumbnail', 'medium', 'large'];
        if (! is_array($variants) || ! in_array($variant, $variants, true)) return $image;

        $level = (string) $preset->level;
        $opacity = max(0.01, min(1, (float) ($config['opacity'] ?? match ($level) {
            'hard' => 0.78, 'light' => 0.35, 'super_light' => 0.12, default => 0.45,
        })));
        $sizePercent = max(1, min(100, (int) ($config['size_percent'] ?? match ($level) {
            'hard' => 58, 'light' => 24, 'super_light' => 12, default => 20,
        })));
        $margin = max(0, min(1000, (int) ($config['margin_px'] ?? 24)));
        $rotation = max(-180, min(180, (int) ($config['rotation'] ?? $config['rotation_degrees'] ?? 0)));
        $strategy = (string) ($config['position_strategy'] ?? match ($level) {
            'random' => 'random', 'hard' => 'tiled', default => 'bottom-right',
        });

        if ($preset->kind === 'image' && $preset->logo_asset_id !== null) {
            $logo = $this->logoBytes($library, (string) $asset->tenant_id, $ownerId, (int) $preset->logo_asset_id);
            if ($logo !== null) {
                $manager = new ImageManager(new Driver());
                $mark = $manager->read($logo);
                $mark->scaleDown(width: max(1, (int) ($image->width() * $sizePercent / 100)));
                if ($rotation !== 0) $mark->rotate($rotation);
                foreach ($this->positions($strategy, (int) $image->width(), (int) $image->height(), (int) $mark->width(), (int) $mark->height(), $margin) as [$x, $y]) {
                    $image->place($mark, 'top-left', $x, $y, (int) round($opacity * 100));
                }
            }
        } elseif ($preset->kind === 'text' && is_string($preset->text) && trim($preset->text) !== '') {
            $this->drawText($image, $preset->text, $opacity, $sizePercent, $rotation, $strategy, $margin);
        }

        return $image;
    }

    private function logoBytes(LibraryType $library, string $tenantId, ?int $ownerId, int $assetId): ?string
    {
        if ($library === LibraryType::SITE) {
            $asset = SiteMediaAsset::query()->forTenant($tenantId)->find($assetId);
        } else {
            $asset = UserMediaAsset::query()->forOwner($tenantId, (int) $ownerId)->find($assetId);
        }
        if ($asset === null || ! str_starts_with((string) $asset->mime_type, 'image/')) return null;

        return Storage::disk((string) $asset->storage_disk)->get((string) $asset->original_path);
    }

    /** @return list<array{int, int}> */
    private function positions(string $strategy, int $width, int $height, int $markWidth, int $markHeight, int $margin): array
    {
        $right = max(0, $width - $markWidth - $margin);
        $bottom = max(0, $height - $markHeight - $margin);
        return match ($strategy) {
            'top-left' => [[$margin, $margin]],
            'top-right' => [[$right, $margin]],
            'bottom-left' => [[$margin, $bottom]],
            'center' => [[max(0, (int) (($width - $markWidth) / 2)), max(0, (int) (($height - $markHeight) / 2))]],
            'random' => [[random_int(0, $right), random_int(0, $bottom)]],
            'tiled' => $this->tilePositions($width, $height, $markWidth, $markHeight, max(20, $margin)),
            default => [[$right, $bottom]],
        };
    }

    /** @return list<array{int, int}> */
    private function tilePositions(int $width, int $height, int $markWidth, int $markHeight, int $gap): array
    {
        $positions = [];
        for ($y = 0; $y < $height; $y += max(1, $markHeight + $gap)) {
            for ($x = 0; $x < $width; $x += max(1, $markWidth + $gap)) $positions[] = [$x, $y];
        }
        return $positions;
    }

    private function drawText(ImageInterface $image, string $text, float $opacity, int $sizePercent, int $rotation, string $strategy, int $margin): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagettftext')) return;
        $width = (int) $image->width();
        $height = (int) $image->height();
        $overlay = imagecreatetruecolor($width, $height);
        imagesavealpha($overlay, true);
        imagefill($overlay, 0, 0, imagecolorallocatealpha($overlay, 0, 0, 0, 127));
        $font = (string) config('media.watermark_font', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf');
        if (! is_file($font)) $font = resource_path('fonts/DejaVuSans.ttf');
        if (! is_file($font)) {\n            $color = imagecolorallocatealpha($overlay, 255, 255, 255, max(0, min(127, 127 - (int) round($opacity * 127))));\n            foreach ($this->positions($strategy, $width, $height, imagefontwidth(5) * strlen($text), imagefontheight(5), $margin) as [$x, $y]) {\n                imagestring($overlay, 5, $x, $y, $text, $color);\n            }\n            ob_start();\n            imagepng($overlay);\n            $bytes = ob_get_clean();\n            imagedestroy($overlay);\n            if (is_string($bytes) && $bytes !== '') $image->place((new ImageManager(new Driver()))->read($bytes), 'top-left', 0, 0);\n            return;\n        }
        $fontSize = max(12, (int) ($width * $sizePercent / 100 / 5));
        $color = imagecolorallocatealpha($overlay, 255, 255, 255, max(0, min(127, 127 - (int) round($opacity * 127))));
        $box = imagettfbbox($fontSize, $rotation, $font, $text);
        if ($box === false) { imagedestroy($overlay); return; }
        $textWidth = abs($box[4] - $box[0]);
        $textHeight = abs($box[5] - $box[1]);
        foreach ($this->positions($strategy, $width, $height, $textWidth, $textHeight, $margin) as [$x, $y]) {
            imagettftext($overlay, $fontSize, $rotation, $x, $y + $textHeight, $color, $font, $text);
        }
        ob_start();
        imagepng($overlay);
        $bytes = ob_get_clean();
        imagedestroy($overlay);
        if (is_string($bytes) && $bytes !== '') $image->place((new ImageManager(new Driver()))->read($bytes), 'top-left', 0, 0);
    }
}
