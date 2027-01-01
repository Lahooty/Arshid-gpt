<?php

declare(strict_types=1);

namespace Modules\Content\Integration\Contracts;

interface ContentPageSummaryLookup
{
    /** @return array{id: int, title: string, slug: string}|null */
    public function findSummary(int $pageId): ?array;

    /** @return array<int, array{id: int, title: string, slug: string}> */
    public function allSummaries(): array;
}
