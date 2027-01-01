<?php

declare(strict_types=1);

namespace Modules\Asset\Integration\Contracts;

interface ContentPageMediaUsageManager
{
    /** @param list<mixed> $blocks */
    public function syncContentPage(int $pageId, array $blocks): void;

    public function removeContentPage(int $pageId): void;
}
