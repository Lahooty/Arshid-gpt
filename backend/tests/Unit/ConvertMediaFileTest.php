<?php

declare(strict_types=1);

namespace Tests\Unit;

use Modules\Asset\Application\Services\ConvertMediaFile;
use Modules\Asset\Application\Services\MediaConversionExecutor;
use RuntimeException;
use Tests\Support\FakeMediaConversionExecutor;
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

    public function test_conversion_workspace_is_removed_after_success(): void
    {
        $before = glob(sys_get_temp_dir().'/arshida-media-*') ?: [];
        $output = pack('N', 24).'ftypisom'.pack('N', 0x200).'isomiso2';

        $this->convertWithFakeExecutor('videos', 'source.webm', 'mp4', $output, 'output.mp4');

        $after = glob(sys_get_temp_dir().'/arshida-media-*') ?: [];
        self::assertSame($before, $after);
    }

    public function test_conversion_workspace_is_removed_after_executor_failure(): void
    {
        $before = glob(sys_get_temp_dir().'/arshida-media-*') ?: [];
        $executor = new class extends MediaConversionExecutor
{
            public function run(array $command, int $timeout): void
            {
                throw new RuntimeException('Simulated conversion failure.');
            }
        };

        try {
            (new ConvertMediaFile($executor))->execute('videos', 'source-bytes', 'webm', 'mp4');
            self::fail('Expected conversion failure was not raised.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated conversion failure.', $exception->getMessage());
        }

        $after = glob(sys_get_temp_dir().'/arshida-media-*') ?: [];
        self::assertSame($before, $after);
    }

    public function test_invalid_conversion_output_is_rejected_and_workspace_is_removed(): void
    {
        $before = glob(sys_get_temp_dir().'/arshida-media-*') ?: [];
        $executor = new FakeMediaConversionExecutor('not-an-mp4-file', 'output.mp4');

        try {
            (new ConvertMediaFile($executor))->execute('videos', 'source-bytes', 'webm', 'mp4');
            self::fail('Invalid conversion output must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('Media conversion output does not match the requested format.', $exception->getMessage());
        }

        $after = glob(sys_get_temp_dir().'/arshida-media-*') ?: [];
        self::assertSame($before, $after);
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
        $executor = new FakeMediaConversionExecutor($output, $outputName);

        $service = new ConvertMediaFile($executor);

        return $service->execute($category, 'source-media-bytes', pathinfo($sourceName, PATHINFO_EXTENSION), $target);
    }
}
