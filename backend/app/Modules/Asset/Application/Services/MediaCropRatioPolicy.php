<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

final class MediaCropRatioPolicy
{
    public const SUPPORTED = ['original', '1:1', '3:4', '4:3', '16:9', '9:16'];

    /**
     * @param array<string, mixed> $configuration
     * @return array<string, mixed>
     */
    public static function normalizeConfiguration(array $configuration): array
    {
        foreach ($configuration['media_types'] ?? [] as $type => $settings) {
            if (! is_array($settings) || ! is_array($settings['crop'] ?? null)) {
                continue;
            }

            $ratio = $settings['crop']['aspect_ratio'] ?? 'original';
            if (! in_array($ratio, self::SUPPORTED, true)) {
                $configuration['media_types'][$type]['crop']['aspect_ratio'] = 'original';
            }
        }

        return $configuration;
    }
}
