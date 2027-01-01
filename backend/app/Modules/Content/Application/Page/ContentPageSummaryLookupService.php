<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Modules\Content\Integration\Contracts\ContentPageSummaryLookup;

final readonly class ContentPageSummaryLookupService implements ContentPageSummaryLookup
{
    public function __construct(private ContentPageRepository $pages) {}

    public function findSummary(int $pageId): ?array
    {
        $page = $this->pages->findById($pageId);

        return $page === null || $page->id === null
            ? null
            : ['id' => $page->id, 'title' => $page->title, 'slug' => $page->slug];
    }

    public function allSummaries(): array
    {
        $summaries = [];
        foreach ($this->pages->listAll() as $page) {
            if ($page->id !== null) {
                $summaries[$page->id] = [
                    'id' => $page->id,
                    'title' => $page->title,
                    'slug' => $page->slug,
                ];
            }
        }

        return $summaries;
    }
}
