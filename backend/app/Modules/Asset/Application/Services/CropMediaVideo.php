<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use DomainException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

final class CropMediaVideo
{
    public function __construct(private readonly MediaConversionExecutor $executor) {}

    /**
     * @return array{contents: string, mime_type: string, extension: string, width: int, height: int}
     */
    public function execute(
        string $contents,
        string $extension,
        int $x,
        int $y,
        int $width,
        int $height,
        int $maxOutputBytes,
    ): array {
        $extension = strtolower($extension);
        if (! in_array($extension, ['mp4', 'webm'], true)) {
            throw new DomainException('فرمت ویدئو برای برش پشتیبانی نمی‌شود.');
        }
        if ($x < 0 || $y < 0 || $width < 1 || $height < 1) {
            throw new DomainException('محدوده برش ویدئو معتبر نیست.');
        }
        if (($x % 2) !== 0 || ($y % 2) !== 0 || ($width % 2) !== 0 || ($height % 2) !== 0) {
            throw new DomainException('مختصات و ابعاد برش ویدئو باید عدد زوج باشند.');
        }

        $directory = sys_get_temp_dir().'/arshida-video-crop-'.Str::random(24);
        if (! File::makeDirectory($directory, 0700, true, true)) {
            throw new RuntimeException('Temporary video crop workspace could not be created.');
        }

        $inputPath = $directory.'/source.'.$extension;
        $outputPath = $directory.'/cropped.'.$extension;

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

            $sourceWidth = (int) $matches[1];
            $sourceHeight = (int) $matches[2];
            if ($sourceWidth < 1 || $sourceHeight < 1 || $x + $width > $sourceWidth || $y + $height > $sourceHeight) {
                throw new DomainException('محدوده برش خارج از ابعاد ویدئو است.');
            }

            $binary = (string) config('media_conversion.ffmpeg_binary', 'ffmpeg');
            $base = [
                $binary,
                '-hide_banner', '-loglevel', 'error', '-nostdin', '-y',
                '-protocol_whitelist', 'file,pipe',
                '-i', $inputPath,
                '-map', '0:v:0',
                '-map', '0:a?',
                '-vf', sprintf('crop=%d:%d:%d:%d', $width, $height, $x, $y),
            ];
            $command = $extension === 'mp4'
                ? [...$base, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $outputPath]
                : [...$base, '-c:v', 'libvpx-vp9', '-deadline', 'good', '-cpu-used', '2', '-crf', '32', '-b:v', '0', '-pix_fmt', 'yuv420p', '-c:a', 'libopus', $outputPath];

            $this->executor->run($command, $timeout);

            $outputSize = filesize($outputPath);
            if (! is_int($outputSize) || $outputSize < 1 || $outputSize > $maxOutputBytes) {
                throw new DomainException('حجم ویدئوی برش‌خورده از سقف مجاز بیشتر است یا خروجی خالی است.');
            }

            $output = file_get_contents($outputPath);
            if (! is_string($output) || ! $this->hasValidSignature($extension, $output)) {
                throw new DomainException('خروجی ویدئوی برش‌خورده معتبر نیست.');
            }

            return [
                'contents' => $output,
                'mime_type' => $extension === 'mp4' ? 'video/mp4' : 'video/webm',
                'extension' => $extension,
                'width' => $width,
                'height' => $height,
            ];
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function hasValidSignature(string $extension, string $contents): bool
    {
        return $extension === 'mp4'
            ? strlen($contents) >= 12 && substr($contents, 4, 4) === 'ftyp'
            : str_starts_with($contents, chr(0x1A).chr(0x45).chr(0xDF).chr(0xA3));
    }
}
