<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Watermark;

use InvalidArgumentException;

final readonly class WatermarkPreset
{
    private const LEVELS = ['random', 'hard', 'light', 'super_light'];

    private const KINDS = ['text', 'image'];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        public string $kind,
        public string $level,
        public ?string $text,
        public array $config,
    ) {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('Unsupported watermark kind.');
        }

        if (! in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('Unsupported watermark level.');
        }

        if ($kind === 'text' && trim((string) $text) === '') {
            throw new InvalidArgumentException('Text watermark requires non-empty text.');
        }

        $opacity = $config['opacity'] ?? null;
        if ($opacity !== null && (! is_numeric($opacity) || (float) $opacity < 0 || (float) $opacity > 1)) {
            throw new InvalidArgumentException('Watermark opacity must be between 0 and 1.');
        }

        $rotation = $config['rotation'] ?? null;
        if ($rotation !== null && (! is_numeric($rotation) || (float) $rotation < -180 || (float) $rotation > 180)) {
            throw new InvalidArgumentException('Watermark rotation must be between -180 and 180 degrees.');
        }
    }

    public function protectsOriginal(): bool
    {
        return false;
    }
}
