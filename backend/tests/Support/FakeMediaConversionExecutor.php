<?php

declare(strict_types=1);

namespace Tests\Support;

use Modules\Asset\Application\Services\MediaConversionExecutor;
use RuntimeException;

final class FakeMediaConversionExecutor extends MediaConversionExecutor
{
    private string $output;

    private string $outputName;

    private string $capturedOutput;

    private ?string $failureMessage;

    public function __construct(string $output, string $outputName, string $capturedOutput = '80x60', ?string $failureMessage = null)
    {
        $this->output = $output;
        $this->outputName = $outputName;
        $this->capturedOutput = $capturedOutput;
        $this->failureMessage = $failureMessage;
    }

    public function runAndCapture(array $command, int $timeout): string
    {
        if ($timeout < 1) {
            throw new RuntimeException('Conversion timeout must be positive.');
        }

        return $this->capturedOutput;
    }

    public function run(array $command, int $timeout): void
    {
        if ($this->failureMessage !== null) {
            throw new RuntimeException($this->failureMessage);
        }

        if ($timeout < 1) {
            throw new RuntimeException('Conversion timeout must be positive.');
        }

        $directory = dirname((string) end($command));
        if (file_put_contents($directory.'/'.$this->outputName, $this->output) === false) {
            throw new RuntimeException('Fake conversion output could not be written.');
        }
    }
}
