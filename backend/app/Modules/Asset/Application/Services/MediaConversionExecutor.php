<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

class MediaConversionExecutor
{
    /**
     * @param array<int, string> $command
     */
    public function run(array $command, int $timeout): void
    {
        $process = new Process($command);
        $process->setTimeout($timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                'Media conversion process failed with exit code %s.',
                (string) $process->getExitCode(),
            ));
        }
    }
}
