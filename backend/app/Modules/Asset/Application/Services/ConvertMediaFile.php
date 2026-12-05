<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

final class ConvertMediaFile
{
    private readonly MediaConversionExecutor $executor;

    public function __construct(MediaConversionExecutor $executor)
    {
        $this->executor = $executor;
    }

    /**
     * @return array{contents: string, mime_type: string, extension: string}
     */
    public function execute(string $category, string $contents, string $sourceExtension, string $targetFormat, int $retryCount = 0): array
    {
        $sourceExtension = $this->safeExtension(strtolower($sourceExtension));
        $targetFormat = strtolower($targetFormat);
        $this->assertSupportedTarget($category, $targetFormat);

        if ($category === 'documents' && $sourceExtension === 'pdf' && $targetFormat === 'pdf') {
            return ['contents' => $contents, 'mime_type' => 'application/pdf', 'extension' => 'pdf'];
        }

        $directory = sys_get_temp_dir().'/arshida-media-'.Str::random(24);
        if (! File::makeDirectory($directory, 0700, true, true)) {
            throw new RuntimeException('Temporary media conversion workspace could not be created.');
        }

        $inputPath = $directory.'/source.'.$sourceExtension;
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

            $maxRetries = max(0, min(5, $retryCount));
            $attempt = 0;
            while (true) {
                try {
                    $this->executor->run($command, $timeout);
                    break;
                } catch (\RuntimeException $exception) {
                    if ($attempt >= $maxRetries) {
                        throw $exception;
                    }
                    $attempt++;
                    $delayMicroseconds = min(2_000_000, 100_000 * (2 ** ($attempt - 1)));
                    Log::warning('Media conversion executor failed; retrying within configured policy.', [
                        'category' => $category,
                        'target_format' => $targetFormat,
                        'attempt' => $attempt,
                        'max_retries' => $maxRetries,
                        'exception' => $exception::class,
                    ]);
                    usleep($delayMicroseconds);
                }
            }

            $output = file_get_contents($outputPath);
            if (! is_string($output) || $output === '') {
                throw new RuntimeException('Media conversion produced no output.');
            }

            if (! $this->hasValidOutputSignature($category, $targetFormat, $output)) {
                throw new RuntimeException('Media conversion output does not match the requested format.');
            }

            return [
                'contents' => $output,
                'mime_type' => $this->canonicalMime($category, $targetFormat),
                'extension' => $targetFormat,
            ];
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

    private function hasValidOutputSignature(string $category, string $format, string $contents): bool
    {
        return match ([$category, $format]) {
            ['videos', 'mp4'] => strlen($contents) >= 12 && substr($contents, 4, 4) === 'ftyp',
            ['videos', 'webm'] => str_starts_with($contents, chr(0x1A).chr(0x45).chr(0xDF).chr(0xA3)),
            ['audio', 'mp3'], ['audios', 'mp3'] => str_starts_with($contents, 'ID3')
                || (strlen($contents) >= 2 && ord($contents[0]) === 0xFF && (ord($contents[1]) & 0xE0) === 0xE0),
            ['audio', 'ogg'], ['audios', 'ogg'] => str_starts_with($contents, 'OggS'),
            ['audio', 'wav'], ['audios', 'wav'] => substr($contents, 0, 4) === 'RIFF' && substr($contents, 8, 4) === 'WAVE',
            ['documents', 'pdf'] => str_starts_with($contents, '%PDF-'),
            default => false,
        };
    }

    private function canonicalMime(string $category, string $format): string
    {
        return match ([$category, $format]) {
            ['videos', 'mp4'] => 'video/mp4',
            ['videos', 'webm'] => 'video/webm',
            ['audio', 'mp3'], ['audios', 'mp3'] => 'audio/mpeg',
            ['audio', 'ogg'], ['audios', 'ogg'] => 'audio/ogg',
            ['audio', 'wav'], ['audios', 'wav'] => 'audio/wav',
            ['documents', 'pdf'] => 'application/pdf',
            default => throw new RuntimeException('The requested media conversion format is not supported.'),
        };
    }
}
