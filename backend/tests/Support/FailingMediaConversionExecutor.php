<?php

declare(strict_types=1);

namespace Tests\Support;

use Modules\Asset\Application\Services\MediaConversionExecutor;
use RuntimeException;

final class FailingMediaConversionExecutor extends MediaConversionExecutor
{
    private string $message;

    public function __construct(string $message)
    {
        $this->message = $message;
    }

    public function run(array $command, int $timeout): void
    {
        throw new RuntimeException($this->message);
    }

    public function runAndCapture(array $command, int $timeout): string
    {
        throw new RuntimeException($this->message);
    }
}
