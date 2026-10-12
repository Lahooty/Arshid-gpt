<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

final class MediaAltTextResolver
{
    public function resolve(?string $override, ?string $pageH1, string $originalName): string
    {
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        if (is_string($pageH1) && trim($pageH1) !== '') {
            return trim($pageH1);
        }

        // A filename is not meaningful alternative text. Missing content context
        // must remain empty rather than silently publishing a misleading fallback.
        return '';
    }
}
