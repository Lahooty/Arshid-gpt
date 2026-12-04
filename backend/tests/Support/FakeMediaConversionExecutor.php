<?php

declare(strict_types=1);

namespace Tests\Support;

use Modules\Asset\Application\Services\MediaConversionExecutor;
use RuntimeException;

final class FakeMediaConversionExecutor extends MediaConversionExecutor
{
    private string $output;

    private string $outputName;

    public function __construct(string $output, string $outputName)
    {
        $this->output = $output;
        $this->outputName = $outputName;
    }

    public function run(array $command, int $timeout): void
    {
        if ($timeout < 1) {
            throw new RuntimeException('Conversion timeout must be positive.');
        }

        $directory = dirname((string) end($command));
        if (file_put_contents($directory.'/'.$this->outputName, $this->output) === false) {
            throw new RuntimeException('Fake conversion output could not be written.');
        }
    }
}
