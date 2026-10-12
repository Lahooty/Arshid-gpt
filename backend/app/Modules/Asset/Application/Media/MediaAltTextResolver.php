<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Media;

final class MediaAltTextResolver
{
    public function resolve(?string $override, ?string $pageH1, string $originalFilename): string
    {
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        if (is_string($pageH1) && trim($pageH1) !== '') {
            return trim($pageH1);
        }

        $filename = pathinfo($originalFilename, PATHINFO_FILENAME);

        return trim(str_replace(['-', '_'], ' ', $filename));
    }
}
