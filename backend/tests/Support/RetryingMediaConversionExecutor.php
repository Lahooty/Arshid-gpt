<?php

declare(strict_types=1);

namespace Tests\Support;

use Modules\Asset\Application\Services\MediaConversionExecutor;
use RuntimeException;

final class RetryingMediaConversionExecutor extends MediaConversionExecutor
{
    public int $attempts = 0;

    public function __construct(
        private readonly string $output,
        private readonly string $outputName,
        private readonly int $failuresBeforeSuccess,
    )
    {
    }

    public function run(array $command, int $timeout): void
    {
        $this->attempts++;
        if ($this->attempts <= $this->failuresBeforeSuccess) {
            throw new RuntimeException('Simulated transient conversion failure.');
        }

        $directory = dirname((string) end($command));
        if (file_put_contents($directory.'/'.$this->outputName, $this->output) === false) {
            throw new RuntimeException('Retry conversion output could not be written.');
        }
    }
}
