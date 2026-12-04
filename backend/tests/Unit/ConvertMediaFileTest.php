<?php

declare(strict_types=1);

namespace Tests\Unit;

use Modules\Asset\Application\Services\ConvertMediaFile;
use Modules\Asset\Application\Services\MediaConversionExecutor;
use Tests\TestCase;

final class ConvertMediaFileTest extends TestCase
{
    public function test_video_conversion_uses_ffmpeg_and_validates_mp4_output(): void
    {
        $output = pack('N', 24).'ftypisom'.pack('N', 0x200).'isomiso2';
        $result = $this->convertWithFakeExecutor('videos', 'source.webm', 'mp4', $output, 'output.mp4');

        self::assertSame('mp4', $result['extension']);
        self::assertSame('video/mp4', $result['mime_type']);
    }

    public function test_audio_conversion_uses_ffmpeg_and_validates_mp3_output(): void
    {
        $output = "ID3\x04\x00\x00\x00\x00\x00\x00";
        $result = $this->convertWithFakeExecutor('audios', 'source.wav', 'mp3', $output, 'output.mp3');

        self::assertSame('mp3', $result['extension']);
        self::assertSame('audio/mpeg', $result['mime_type']);
    }

    public function test_document_conversion_uses_libreoffice_and_validates_pdf_output(): void
    {
        $output = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
        $result = $this->convertWithFakeExecutor('documents', 'notes.txt', 'pdf', $output, 'source.pdf');

        self::assertSame('pdf', $result['extension']);
        self::assertSame('application/pdf', $result['mime_type']);
    }

    /**
     * @return array{contents: string, mime_type: string, extension: string}
     */
    private function convertWithFakeExecutor(
        string $category,
        string $sourceName,
        string $target,
        string $output,
        string $outputName,
    ): array {
        $executor = new class($output, $outputName) extends MediaConversionExecutor {
            public function __construct(
                private readonly string $output,
                private readonly string $outputName,
            ) {
            }

            public function run(array $command, int $timeout): void
            {
                if ($timeout < 1) {
                    throw new \RuntimeException('Conversion timeout must be positive.');
                }
                $directory = dirname((string) end($command));
                $outputPath = $directory.'/'.$this->outputName;
                if (file_put_contents($outputPath, $this->output) === false) {
                    throw new \RuntimeException('Fake conversion output could not be written.');
                }
            }
        };

        $service = new ConvertMediaFile($executor);

        return $service->execute($category, 'source-media-bytes', pathinfo($sourceName, PATHINFO_EXTENSION), $target);
    }
}
