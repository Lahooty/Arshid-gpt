<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Services;

/**
 * Resolves alt text per placement, because the same asset can appear on
 * multiple pages whose H1/title values differ.
 */
final class EffectiveAltTextResolver
{
    public function resolve(
        ?string $override,
        bool $overrideSet,
        ?string $contentHeading,
    ): string {
        if ($overrideSet) {
            return trim((string) $override);
        }

        return trim((string) $contentHeading);
    }
}
