<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Media;

enum WatermarkLevel: string
{
    case RANDOM = 'random';
    case HARD = 'hard';
    case LIGHT = 'light';
    case SUPER_LIGHT = 'super_light';

    /** @return array{opacity: int, size_percent: int, position_strategy: string} */
    public function defaults(): array
    {
        return match ($this) {
            self::RANDOM => ['opacity' => 45, 'size_percent' => 20, 'position_strategy' => 'random'],
            self::HARD => ['opacity' => 78, 'size_percent' => 58, 'position_strategy' => 'tiled'],
            self::LIGHT => ['opacity' => 35, 'size_percent' => 24, 'position_strategy' => 'bottom-right'],
            self::SUPER_LIGHT => ['opacity' => 12, 'size_percent' => 12, 'position_strategy' => 'bottom-right'],
        };
    }
}
