<?php

declare(strict_types=1);

namespace Tests\Integration;

use Modules\Asset\Application\Services\ConvertMediaFile;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MediaConversionFormatIntegrationTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['ffmpeg', 'ffprobe', 'soffice'] as $binary) {
            self::assertNotFalse($this->findBinary($binary), sprintf('%s must be installed for media format integration tests.', $binary));
        }

        $this->workspace = sys_get_temp_dir().'/arshida-media-formats-'.bin2hex(random_bytes(8));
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

    public function test_real_ffmpeg_converts_video_to_webm_with_video_and_audio_streams(): void
    {
        $source = $this->workspace.'/source.mp4';
        $this->runCommand([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=size=64x64:rate=12:duration=0.6',
            '-f', 'lavfi', '-i', 'sine=frequency=700:duration=0.6',
            '-shortest', '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', $source,
        ]);

        $result = app(ConvertMediaFile::class)->execute('videos', (string) file_get_contents($source), 'mp4', 'webm');
        $output = $this->workspace.'/converted.webm';
        self::assertSame('video/webm', $result['mime_type']);
        self::assertSame('webm', $result['extension']);
        self::assertGreaterThan(0, file_put_contents($output, $result['contents']));

        $streams = $this->runCommand([
            'ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,codec_name',
            '-of', 'csv=p=0', $output,
        ]);
        self::assertStringContainsString('video', $streams);
        self::assertStringContainsString('audio', $streams);
        self::assertStringContainsString('vp9', $streams);
        self::assertStringContainsString('opus', $streams);
    }

    public function test_real_ffmpeg_converts_audio_to_ogg_and_wav_with_expected_codecs(): void
    {
        $source = $this->workspace.'/source.wav';
        $this->runCommand([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=0.6',
            '-c:a', 'pcm_s16le', $source,
        ]);
        $contents = (string) file_get_contents($source);

        foreach ([
            ['ogg', 'audio/ogg', 'vorbis'],
            ['wav', 'audio/wav', 'pcm_s16le'],
        ] as [$format, $mime, $codec]) {
            $result = app(ConvertMediaFile::class)->execute('audio', $contents, 'wav', $format);
            $output = $this->workspace.'/converted.'.$format;
            self::assertSame($mime, $result['mime_type']);
            self::assertSame($format, $result['extension']);
            self::assertGreaterThan(0, file_put_contents($output, $result['contents']));

            $probe = $this->runCommand([
                'ffprobe', '-v', 'error', '-select_streams', 'a:0',
                '-show_entries', 'stream=codec_name', '-of', 'default=noprint_wrappers=1:nokey=1', $output,
            ]);
            self::assertSame($codec, trim($probe));
        }
    }

    public function test_real_libreoffice_converts_rtf_document_to_pdf(): void
    {
        $source = $this->workspace.'/notes.rtf';
        $rtf = "{\\rtf1\\ansi Arshida document conversion integration test.}";
        self::assertGreaterThan(0, file_put_contents($source, $rtf));

        $result = app(ConvertMediaFile::class)->execute('documents', $rtf, 'rtf', 'pdf');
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
