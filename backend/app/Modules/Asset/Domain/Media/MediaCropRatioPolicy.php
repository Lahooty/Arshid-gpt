<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Media;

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

    /**
     * @param array<string, mixed> $cropPolicy
     */
    public static function allowsCropDimensions(array $cropPolicy, int $width, int $height): bool
    {
        if ($width < 1 || $height < 1 || ($cropPolicy['enabled'] ?? true) !== true) {
            return false;
        }

        $mode = array_key_exists('mode', $cropPolicy) ? $cropPolicy['mode'] : 'free';
        if (! is_string($mode) || ! in_array($mode, ['free', 'fixed'], true)) {
            return false;
        }

        if ($mode === 'free') {
            return true;
        }

        $ratio = (string) ($cropPolicy['aspect_ratio'] ?? 'original');

        return $ratio === 'original' || self::matchesRatio($width, $height, $ratio);
    }

    /**
     * @param array<string, mixed> $cropPolicy
     */
    public static function allowsEditorSelection(
        array $cropPolicy,
        string $selectedRatio,
        int $width,
        int $height,
    ): bool {
        if (! self::allowsCropDimensions($cropPolicy, $width, $height)
            || ! in_array($selectedRatio, self::SUPPORTED, true)) {
            return false;
        }

        $mode = array_key_exists('mode', $cropPolicy) ? $cropPolicy['mode'] : 'free';
        $configuredRatio = (string) ($cropPolicy['aspect_ratio'] ?? 'original');
        if ($mode === 'fixed' && $configuredRatio !== 'original' && $selectedRatio !== $configuredRatio) {
            return false;
        }

        return $selectedRatio === 'original' || self::matchesRatio($width, $height, $selectedRatio);
    }

    private static function matchesRatio(int $width, int $height, string $ratio): bool
    {
        if (! in_array($ratio, self::SUPPORTED, true) || $ratio === 'original' || $height < 1) {
            return false;
        }

        [$ratioWidth, $ratioHeight] = array_map('floatval', explode(':', $ratio, 2));

        return abs(($width / $height) - ($ratioWidth / $ratioHeight)) <= 0.02;
    }
}
