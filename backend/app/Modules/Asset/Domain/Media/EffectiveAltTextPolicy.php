<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Media;

final class EffectiveAltTextPolicy
{
    public function resolve(?string $override, bool $overrideSet, ?string $contentHeading): string
    {
        if ($overrideSet) {
            return trim((string) $override);
        }

        return trim((string) $contentHeading);
    }
}
