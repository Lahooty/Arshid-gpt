<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

use Modules\Asset\Domain\Media\MediaCropRatioPolicy as DomainMediaCropRatioPolicy;

final class MediaCropRatioPolicy
{
    public const SUPPORTED = DomainMediaCropRatioPolicy::SUPPORTED;

    /** @param array<string, mixed> $configuration
     *  @return array<string, mixed>
     */
    public static function normalizeConfiguration(array $configuration): array
    {
        return DomainMediaCropRatioPolicy::normalizeConfiguration($configuration);
    }

    /** @param array<string, mixed> $cropPolicy */
    public static function allowsCropDimensions(array $cropPolicy, int $width, int $height): bool
    {
        return DomainMediaCropRatioPolicy::allowsCropDimensions($cropPolicy, $width, $height);
    }

    /** @param array<string, mixed> $cropPolicy */
    public static function allowsEditorSelection(array $cropPolicy, string $selectedRatio, int $width, int $height): bool
    {
        return DomainMediaCropRatioPolicy::allowsEditorSelection($cropPolicy, $selectedRatio, $width, $height);
    }
}
