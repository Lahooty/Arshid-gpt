<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

final class ConvertMediaFile
{
    public function __construct(private readonly MediaConversionExecutor $executor) {}

    /**
     * @return array{contents: string, mime_type: string, extension: string}
     */
    public function execute(string $category, string $contents, string $sourceExtension, string $targetFormat): array
    {
        $sourceExtension = strtolower($sourceExtension);
        $targetFormat = strtolower($targetFormat);
        $this->assertSupportedTarget($category, $targetFormat);

        if ($category === 'documents' && $sourceExtension === 'pdf' && $targetFormat === 'pdf') {
            return ['contents' => $contents, 'mime_type' => 'application/pdf', 'extension' => 'pdf'];
        }

        $directory = sys_get_temp_dir().'/arshida-media-'.Str::random(24);
        if (! File::makeDirectory($directory, 0700, true, true)) {
            throw new RuntimeException('Temporary media conversion workspace could not be created.');
        }

        $inputPath = $directory.'/source.'.$this->safeExtension($sourceExtension);
        $outputPath = $directory.'/'.($category === 'documents' ? 'source' : 'output').'.'.$targetFormat;

        try {
            if (file_put_contents($inputPath, $contents, LOCK_EX) === false) {
                throw new RuntimeException('Temporary media source could not be written.');
            }

            $timeout = max(10, (int) config('media_conversion.timeout_seconds', 300));
            $command = match ($category) {
                'videos' => $this->videoCommand($inputPath, $outputPath, $targetFormat),
                'audio', 'audios' => $this->audioCommand($inputPath, $outputPath, $targetFormat),
                'documents' => $this->documentCommand($inputPath, $outputPath, $directory, $targetFormat),
                default => throw new RuntimeException('This media category does not support conversion.'),
            };

            $this->executor->run($command, $timeout);

            $output = file_get_contents($outputPath);
            if (! is_string($output) || $output === '') {
                throw new RuntimeException('Media conversion produced no output.');
            }

            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($output);
            if (! is_string($mime) || ! in_array($mime, $this->expectedMimes($category, $targetFormat), true)) {
                throw new RuntimeException('Media conversion output does not match the requested format.');
            }

            return ['contents' => $output, 'mime_type' => $mime, 'extension' => $targetFormat];
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function assertSupportedTarget(string $category, string $format): void
    {
        $allowed = match ($category) {
            'videos' => ['mp4', 'webm'],
            'audio', 'audios' => ['mp3', 'ogg', 'wav'],
            'documents' => ['pdf'],
            default => [],
        };

        if (! in_array($format, $allowed, true)) {
            throw new RuntimeException('The requested media conversion format is not supported.');
        }
    }

    private function safeExtension(string $extension): string
    {
        if (! preg_match('/^[a-z0-9]{1,12}$/', $extension)) {
            throw new RuntimeException('The source file extension is invalid for conversion.');
        }

        return $extension;
    }

    /**
     * @return array<int, string>
     */
    private function videoCommand(string $input, string $output, string $format): array
    {
        $binary = (string) config('media_conversion.ffmpeg_binary', 'ffmpeg');
        $base = [$binary, '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-i', $input, '-map', '0:v:0', '-map', '0:a?'];

        return $format === 'mp4'
            ? [...$base, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $output]
            : [...$base, '-c:v', 'libvpx-vp9', '-deadline', 'good', '-cpu-used', '2', '-crf', '32', '-b:v', '0', '-c:a', 'libopus', $output];
    }

    /**
     * @return array<int, string>
     */
    private function audioCommand(string $input, string $output, string $format): array
    {
        $binary = (string) config('media_conversion.ffmpeg_binary', 'ffmpeg');
        $base = [$binary, '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-i', $input, '-vn'];

        return match ($format) {
            'mp3' => [...$base, '-c:a', 'libmp3lame', '-b:a', '192k', $output],
            'ogg' => [...$base, '-c:a', 'libvorbis', '-q:a', '5', $output],
            'wav' => [...$base, '-c:a', 'pcm_s16le', $output],
            default => throw new RuntimeException('The requested audio format is not supported.'),
        };
    }

    /**
     * @return array<int, string>
     */
    private function documentCommand(string $input, string $output, string $directory, string $format): array
    {
        if ($format !== 'pdf') {
            throw new RuntimeException('Only PDF document output is supported.');
        }

        $binary = (string) config('media_conversion.libreoffice_binary', 'soffice');
        $profile = 'file://'.$directory.'/profile';

        return [$binary, '--headless', '-env:UserInstallation='.$profile, '--convert-to', 'pdf', '--outdir', $directory, $input];
    }

    /**
     * @return array<int, string>
     */
    private function expectedMimes(string $category, string $format): array
    {
        return match ($category) {
            'videos' => $format === 'mp4' ? ['video/mp4'] : ['video/webm'],
            'audio', 'audios' => match ($format) {
                'mp3' => ['audio/mpeg'],
                'ogg' => ['audio/ogg', 'application/ogg'],
                'wav' => ['audio/wav', 'audio/x-wav'],
                default => [],
            },
            'documents' => ['application/pdf'],
            default => [],
        };
    }
}
