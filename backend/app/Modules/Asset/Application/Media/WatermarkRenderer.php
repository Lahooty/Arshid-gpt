<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Domain\Media\WatermarkLevel;
use Modules\Asset\Infrastructure\Persistence\Eloquent\MediaAssetModel;

final class WatermarkRenderer
{
    /**
     * The renderer is intentionally fed an already-resized derivative, never the immutable original.
     * It supports image-logo overlays; text watermarks are rendered through GD into a transparent
     * overlay so opacity and rotation are real pixels, not CSS presentation.
     */
    public function apply(ImageInterface $image, MediaAssetModel $asset, string $variant): ImageInterface
    {
        $profile = DB::table('media_watermark_profiles')
            ->where('tenant_id', $asset->tenant_id)
            ->whereNull('deleted_at')
            ->where('enabled', true)
            ->where(function ($query) use ($asset): void {
                $query->where(function ($q): void {
                    $q->where('scope_type', 'site')->whereNull('scope_id');
                })->orWhere(function ($q) use ($asset): void {
                    $q->where('scope_type', 'folder')->where('scope_id', $asset->folder_id);
                })->orWhere(function ($q) use ($asset): void {
                    $q->where('scope_type', 'user')->where('scope_id', $asset->owner_user_id);
                });
            })
            ->orderByRaw("CASE scope_type WHEN 'folder' THEN 1 WHEN 'user' THEN 2 ELSE 3 END")
            ->first();

        if ($profile === null) {
            return $image;
        }

        $variants = is_array($profile->variants) ? $profile->variants : json_decode((string) $profile->variants, true);
        if (! is_array($variants) || ! in_array($variant, $variants, true)) {
            return $image;
        }

        $width = (int) $image->width();
        $height = (int) $image->height();
        $margin = max(0, (int) $profile->margin_px);
        $opacity = max(1, min(100, (int) $profile->opacity));
        $sizePercent = max(1, min(100, (int) $profile->size_percent));
        $level = WatermarkLevel::tryFrom((string) $profile->level) ?? WatermarkLevel::LIGHT;
        $strategy = (string) ($profile->position_strategy ?: $level->defaults()['position_strategy']);

        if ($profile->watermark_type === 'image' && $profile->logo_disk && $profile->logo_path) {
            $logoBytes = Storage::disk($profile->logo_disk)->get($profile->logo_path);
            $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver());
            $logo = $manager->read($logoBytes);
            $logo->scaleDown(width: max(1, (int) ($width * $sizePercent / 100)));
            if ((int) $profile->rotation_degrees !== 0) {
                $logo->rotate((int) $profile->rotation_degrees);
            }
            foreach ($this->positions($strategy, $width, $height, (int) $logo->width(), (int) $logo->height(), $margin) as [$x, $y]) {
                $image->place($logo, 'top-left', $x, $y, $opacity);
            }
        }

        if ($profile->watermark_type === 'text' && is_string($profile->text_content) && trim($profile->text_content) !== '') {
            $this->drawTextOverlay($image, $profile->text_content, $opacity, $sizePercent, (int) $profile->rotation_degrees, $strategy, $margin);
        }

        return $image;
    }

    /** @return list<array{int, int}> */
    private function positions(string $strategy, int $width, int $height, int $markWidth, int $markHeight, int $margin): array
    {
        $right = max($margin, $width - $markWidth - $margin);
        $bottom = max($margin, $height - $markHeight - $margin);
        return match ($strategy) {
            'top-left' => [[$margin, $margin]],
            'top-right' => [[$right, $margin]],
            'bottom-left' => [[$margin, $bottom]],
            'center' => [[max(0, (int) (($width - $markWidth) / 2)), max(0, (int) (($height - $markHeight) / 2))]],
            'random' => [[random_int($margin, max($margin, $right)), random_int($margin, max($margin, $bottom))]],
            'tiled' => $this->tilePositions($width, $height, $markWidth, $markHeight, max(24, $margin)),
            default => [[$right, $bottom]],
        };
    }

    /** @return list<array{int, int}> */
    private function tilePositions(int $width, int $height, int $markWidth, int $markHeight, int $gap): array
    {
        $positions = [];
        for ($y = 0; $y < $height; $y += max($markHeight + $gap, 1)) {
            for ($x = 0; $x < $width; $x += max($markWidth + $gap, 1)) {
                $positions[] = [$x, $y];
            }
        }
        return $positions;
    }

    private function drawTextOverlay(ImageInterface $image, string $text, int $opacity, int $sizePercent, int $rotation, string $strategy, int $margin): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagettftext')) {
            // Image overlays still work without FreeType; text is omitted rather than rendered with an
            // unpredictable bitmap font. The health/configuration screen should report this capability.
            return;
        }

        $width = (int) $image->width();
        $height = (int) $image->height();
        $overlay = imagecreatetruecolor($width, $height);
        imagesavealpha($overlay, true);
        $transparent = imagecolorallocatealpha($overlay, 0, 0, 0, 127);
        imagefill($overlay, 0, 0, $transparent);
        $font = (string) config('media.watermark_font', resource_path('fonts/DejaVuSans.ttf'));
        if (! is_file($font)) {
            imagedestroy($overlay);
            return;
        }
        $fontSize = max(12, (int) ($width * $sizePercent / 100 / 5));
        $alpha = 127 - (int) round($opacity * 1.27);
        $color = imagecolorallocatealpha($overlay, 255, 255, 255, max(0, min(127, $alpha)));
        $box = imagettfbbox($fontSize, $rotation, $font, $text);
        if ($box === false) {
            imagedestroy($overlay);
            return;
        }
        $textWidth = abs($box[4] - $box[0]);
        $textHeight = abs($box[5] - $box[1]);
        $positions = $this->positions($strategy, $width, $height, $textWidth, $textHeight, $margin);
        foreach ($positions as [$x, $y]) {
            imagettftext($overlay, $fontSize, $rotation, $x, $y + $textHeight, $color, $font, $text);
        }
        ob_start();
        imagepng($overlay);
        $bytes = ob_get_clean();
        imagedestroy($overlay);
        if (is_string($bytes) && $bytes !== '') {
            $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver());
            $image->place($manager->read($bytes), 'top-left', 0, 0);
        }
    }
}
