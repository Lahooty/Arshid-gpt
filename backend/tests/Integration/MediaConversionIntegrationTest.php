<?php

declare(strict_types=1);

namespace Tests\Integration;

use Modules\Asset\Application\Services\ConvertMediaFile;
use Modules\Asset\Application\Services\CropMediaVideo;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MediaConversionIntegrationTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['ffmpeg', 'ffprobe', 'soffice'] as $binary) {
            $this->assertNotFalse($this->findBinary($binary), sprintf('%s must be installed for media integration tests.', $binary));
        }

        $this->workspace = sys_get_temp_dir().'/arshida-media-integration-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->workspace, 0700, true));
    }

    protected function tearDown(): void
    {
        if (isset($this->workspace) && is_dir($this->workspace)) {
            foreach (glob($this->workspace.'/*') ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($this->workspace);
        }

        parent::tearDown();
    }

    public function test_real_ffmpeg_converts_video_to_mp4_and_ffprobe_reads_video_stream(): void
    {
        $source = $this->workspace.'/source.mp4';
        $this->runCommand([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'color=c=black:s=64x64:d=0.6',
            '-f', 'lavfi', '-i', 'sine=frequency=1000:duration=0.6',
            '-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-movflags', '+faststart', $source,
        ]);

        $result = app(ConvertMediaFile::class)->execute('videos', (string) file_get_contents($source), 'mp4', 'mp4');
        $output = $this->workspace.'/converted.mp4';
        self::assertSame('video/mp4', $result['mime_type']);
        self::assertSame('mp4', $result['extension']);
        self::assertNotSame('', $result['contents']);
        self::assertGreaterThan(0, file_put_contents($output, $result['contents']));

        $probe = $this->runCommand(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_type', '-of', 'default=noprint_wrappers=1:nokey=1', $output]);
        self::assertSame('video', trim($probe));
    }

    public function test_real_ffmpeg_crops_video_and_ffprobe_confirms_requested_dimensions(): void
    {
        $source = $this->workspace.'/crop-source.mp4';
        $this->runCommand([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=size=96x64:rate=24:duration=0.8',
            '-f', 'lavfi', '-i', 'sine=frequency=660:duration=0.8',
            '-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-movflags', '+faststart', $source,
        ]);

        $result = app(CropMediaVideo::class)->execute(
            (string) file_get_contents($source),
            'mp4',
            8,
            6,
            48,
            32,
            5 * 1024 * 1024,
        );
        $output = $this->workspace.'/cropped.mp4';
        self::assertSame('video/mp4', $result['mime_type']);
        self::assertSame('mp4', $result['extension']);
        self::assertSame(48, $result['width']);
        self::assertSame(32, $result['height']);
        self::assertGreaterThan(0, file_put_contents($output, $result['contents']));

        $probe = $this->runCommand([
            'ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=width,height',
            '-of', 'csv=s=x:p=0', $output,
        ]);
        self::assertSame('48x32', trim($probe));
    }

    public function test_real_ffmpeg_converts_wav_to_mp3_and_ffprobe_reads_audio_stream(): void
    {
        $source = $this->workspace.'/source.wav';
        $this->runCommand([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=0.6',
            '-c:a', 'pcm_s16le', $source,
        ]);

        $result = app(ConvertMediaFile::class)->execute('audio', (string) file_get_contents($source), 'wav', 'mp3');
        $output = $this->workspace.'/converted.mp3';
        self::assertSame('audio/mpeg', $result['mime_type']);
        self::assertSame('mp3', $result['extension']);
        self::assertNotSame('', $result['contents']);
        self::assertGreaterThan(0, file_put_contents($output, $result['contents']));

        $probe = $this->runCommand(['ffprobe', '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=codec_name', '-of', 'default=noprint_wrappers=1:nokey=1', $output]);
        self::assertSame('mp3', trim($probe));
    }

    public function test_real_libreoffice_converts_text_document_to_valid_pdf(): void
    {
        $source = $this->workspace.'/notes.txt';
        self::assertGreaterThan(0, file_put_contents($source, 'Arshida media conversion integration test\nReal LibreOffice PDF output.\n'));

        $result = app(ConvertMediaFile::class)->execute('documents', (string) file_get_contents($source), 'txt', 'pdf');
        self::assertSame('application/pdf', $result['mime_type']);
        self::assertSame('pdf', $result['extension']);
        self::assertStringStartsWith('%PDF-', $result['contents']);
        self::assertGreaterThan(100, strlen($result['contents']));
        self::assertStringContainsString('%%EOF', $result['contents']);
    }

    /** @param array<int, string> $command */
    private function runCommand(array $command): string
    {
        $process = new Process($command);
        $process->setTimeout(60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'Command failed (%s): %s',
                $process->getExitCode(),
                trim($process->getErrorOutput().' '.$process->getOutput()),
            ));
        }

        return $process->getOutput();
    }

    private function findBinary(string $binary): ?string
    {
        $process = new Process(['bash', '-lc', 'command -v '.escapeshellarg($binary)]);
        $process->run();

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }
}
