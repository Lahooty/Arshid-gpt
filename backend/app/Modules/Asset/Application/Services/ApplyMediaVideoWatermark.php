<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use DomainException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Imagick;
use ImagickDraw;
use ImagickPixel;
use RuntimeException;

final class ApplyMediaVideoWatermark
{
    public function __construct(private readonly MediaConversionExecutor $executor)
    {
    }

    /**
     * @param array<string, mixed> $preset
     * @return array{contents: string, mime_type: string, extension: string, width: int, height: int, preset_id: int, preset_name: string, preset_level: string, random_seed: int|null, config_version: int}
     */
    public function execute(
        string $contents,
        string $extension,
        array $preset,
        ?string $logoBytes,
        string $watermarkMode,
        int $maxOutputBytes,
    ): array {
        $extension = strtolower($extension);
        if (! in_array($extension, ['mp4', 'webm'], true)) {
            throw new DomainException('فرمت ویدئو برای واترمارک پشتیبانی نمی‌شود.');
        }

        $config = $preset['config'] ?? [];
        if (! is_array($config)) {
            throw new DomainException('تنظیمات قالب واترمارک معتبر نیست.');
        }

        $kind = (string) ($preset['kind'] ?? '');
        if (! in_array($kind, ['text', 'image'], true)) {
            throw new DomainException('نوع واترمارک معتبر نیست.');
        }
        $level = strtolower(str_replace([' ', '-'], '_', (string) ($preset['level'] ?? '')));
        if (! in_array($level, ['random', 'hard', 'light', 'super_light'], true)) {
            throw new DomainException('سطح واترمارک معتبر نیست.');
        }

        $defaults = match ($watermarkMode) {
            'hard' => ['opacity' => 0.82, 'scale' => 0.32, 'tile' => true],
            'medium' => ['opacity' => 0.48, 'scale' => 0.22, 'tile' => false],
            default => ['opacity' => 0.18, 'scale' => 0.12, 'tile' => false],
        };
        $opacity = max(0.01, min(1.0, (float) ($config['opacity'] ?? $defaults['opacity'])));
        $scale = max(0.04, min(0.5, (float) ($config['scale'] ?? $defaults['scale'])));
        $rotation = max(-180, min(180, (float) ($config['rotation'] ?? 0)));
        $margin = max(4, min(200, (int) ($config['edge_padding'] ?? $config['margin'] ?? 24)));
        $spacing = max(20, min(1000, (int) ($config['tile_spacing'] ?? 180)));
        $tile = (bool) ($config['tile'] ?? $defaults['tile']);
        $anchors = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'center'];
        $randomSeed = $level === 'random' ? random_int(1, PHP_INT_MAX) : null;
        $position = $level === 'random'
            ? $anchors[$randomSeed % count($anchors)]
            : (string) ($config['placement'] ?? $config['position'] ?? 'bottom-right');
        if (! in_array($position, $anchors, true)) {
            throw new DomainException('جایگاه واترمارک معتبر نیست.');
        }

        if ($kind === 'text' && trim((string) ($preset['text'] ?? '')) === '') {
            throw new DomainException('متن واترمارک خالی است.');
        }
        if ($kind === 'image' && (! is_string($logoBytes) || $logoBytes === '')) {
            throw new DomainException('لوگوی واترمارک تعریف نشده است.');
        }

        $directory = sys_get_temp_dir().'/arshida-video-watermark-'.Str::random(24);
        if (! File::makeDirectory($directory, 0700, true, true)) {
            throw new RuntimeException('Temporary video watermark workspace could not be created.');
        }

        $inputPath = $directory.'/source.'.$extension;
        $overlayPath = $directory.'/watermark.png';
        $outputPath = $directory.'/watermarked.'.$extension;
        $mark = null;
        $canvas = null;

        try {
            if (file_put_contents($inputPath, $contents, LOCK_EX) === false) {
                throw new RuntimeException('Temporary video source could not be written.');
            }

            $timeout = max(10, (int) config('media_conversion.timeout_seconds', 300));
            $probe = $this->executor->runAndCapture([
                (string) config('media_conversion.ffprobe_binary', 'ffprobe'),
                '-v', 'error',
                '-protocol_whitelist', 'file,pipe',
                '-select_streams', 'v:0',
                '-show_entries', 'stream=width,height',
                '-of', 'csv=s=x:p=0',
                $inputPath,
            ], $timeout);
            if (! preg_match('/^(\d+)x(\d+)$/', trim($probe), $matches)) {
                throw new DomainException('ابعاد ویدئو از اطلاعات فنی فایل قابل تشخیص نیست.');
            }

            $width = (int) $matches[1];
            $height = (int) $matches[2];
            if ($width < 1 || $height < 1 || ($width * $height) > 50000000) {
                throw new DomainException('ابعاد ویدئو برای اعمال واترمارک پشتیبانی نمی‌شود.');
            }

            $canvas = new Imagick;
            $canvas->newImage($width, $height, new ImagickPixel('transparent'), 'png');
            $canvas->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

            if ($kind === 'text') {
                $text = trim((string) $preset['text']);
                $color = (string) ($config['color'] ?? '#ffffff');
                if (! preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                    throw new DomainException('رنگ واترمارک معتبر نیست.');
                }
                $draw = new ImagickDraw;
                $draw->setFont('DejaVu-Sans');
                $draw->setFontSize(max(10, min(160, (int) ($config['font_size'] ?? max(18, (int) ($width * $scale * 0.55))))));
                $draw->setFillColor(new ImagickPixel($color));
                $draw->setFillOpacity($opacity);
                $metrics = $canvas->queryFontMetrics($draw, $text);
                $textWidth = max(1, (int) ceil($metrics['textWidth']));
                $textHeight = max(1, (int) ceil($metrics['textHeight']));
                $mark = new Imagick;
                $mark->newImage($textWidth + 8, $textHeight + 8, new ImagickPixel('transparent'), 'png');
                $mark->annotateImage($draw, 4, $textHeight + 4, 0, $text);
                $draw->clear();
            } else {
                $mark = new Imagick;
                if (! $mark->readImageBlob((string) $logoBytes)) {
                    throw new DomainException('فایل لوگوی واترمارک قابل خواندن نیست.');
                }
                $mark->setIteratorIndex(0);
                $mark->setImageFormat('png');
                $mark->resizeImage(max(24, (int) ($width * $scale)), 0, Imagick::FILTER_LANCZOS, 1);
                $mark->evaluateImage(Imagick::EVALUATE_MULTIPLY, $opacity, Imagick::CHANNEL_ALPHA);
            }

            if ($rotation !== 0.0) {
                $mark->rotateImage(new ImagickPixel('transparent'), $rotation);
            }
            $mark->setImagePage(0, 0, 0, 0);
            $markWidth = $mark->getImageWidth();
            $markHeight = $mark->getImageHeight();

            if ($tile) {
                $stepX = max($spacing, $markWidth + $margin);
                $stepY = max($spacing, $markHeight + $margin);
                $placements = 0;
                for ($y = $margin; $y + $markHeight < $height; $y += $stepY) {
                    for ($x = $margin; $x + $markWidth < $width; $x += $stepX) {
                        $canvas->compositeImage($mark, Imagick::COMPOSITE_OVER, $x, $y);
                        $placements++;
                        if ($placements >= 500) {
                            break 2;
                        }
                    }
                }
            } else {
                [$x, $y] = $this->position($position, $width, $height, $markWidth, $markHeight, $margin);
                $canvas->compositeImage($mark, Imagick::COMPOSITE_OVER, $x, $y);
            }

            $overlay = $canvas->getImageBlob();
            if ($overlay === '' || file_put_contents($overlayPath, $overlay, LOCK_EX) === false) {
                throw new RuntimeException('Video watermark overlay could not be written.');
            }

            $base = [
                (string) config('media_conversion.ffmpeg_binary', 'ffmpeg'),
                '-hide_banner', '-loglevel', 'error', '-nostdin', '-y',
                '-protocol_whitelist', 'file,pipe',
                '-i', $inputPath,
                '-i', $overlayPath,
                '-filter_complex', '[0:v][1:v]overlay=0:0:format=auto[v]',
                '-map', '[v]',
                '-map', '0:a?',
            ];
            $command = $extension === 'mp4'
                ? [...$base, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $outputPath]
                : [...$base, '-c:v', 'libvpx-vp9', '-deadline', 'good', '-cpu-used', '2', '-crf', '32', '-b:v', '0', '-pix_fmt', 'yuv420p', '-c:a', 'libopus', $outputPath];

            $this->executor->run($command, $timeout);

            $outputSize = filesize($outputPath);
            if (! is_int($outputSize) || $outputSize < 1 || $outputSize > $maxOutputBytes) {
                throw new DomainException('حجم ویدئوی واترمارک‌شده از سقف مجاز بیشتر است یا خروجی خالی است.');
            }
            $output = file_get_contents($outputPath);
            if (! is_string($output) || ! $this->hasValidSignature($extension, $output)) {
                throw new DomainException('خروجی ویدئوی واترمارک‌شده معتبر نیست.');
            }

            return [
                'contents' => $output,
                'mime_type' => $extension === 'mp4' ? 'video/mp4' : 'video/webm',
                'extension' => $extension,
                'width' => $width,
                'height' => $height,
                'preset_id' => (int) ($preset['id'] ?? 0),
                'preset_name' => (string) ($preset['name'] ?? ''),
                'preset_level' => $level,
                'random_seed' => $randomSeed,
                'config_version' => (int) ($preset['config_version'] ?? 1),
            ];
        } finally {
            if ($mark instanceof Imagick) {
                $mark->clear();
            }
            if ($canvas instanceof Imagick) {
                $canvas->clear();
            }
            File::deleteDirectory($directory);
        }
    }

    /** @return array{0:int,1:int} */
    private function position(string $position, int $width, int $height, int $markWidth, int $markHeight, int $margin): array
    {
        return match ($position) {
            'top-left' => [$margin, $margin],
            'top-right' => [$width - $markWidth - $margin, $margin],
            'bottom-left' => [$margin, $height - $markHeight - $margin],
            'center' => [intdiv($width - $markWidth, 2), intdiv($height - $markHeight, 2)],
            default => [$width - $markWidth - $margin, $height - $markHeight - $margin],
        };
    }

    private function hasValidSignature(string $extension, string $contents): bool
    {
        return $extension === 'mp4'
            ? strlen($contents) >= 12 && substr($contents, 4, 4) === 'ftyp'
            : str_starts_with($contents, chr(0x1A).chr(0x45).chr(0xDF).chr(0xA3));
    }
}
