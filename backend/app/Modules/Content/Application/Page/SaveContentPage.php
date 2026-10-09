<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Modules\Content\Domain\Page\ContentPage;

final readonly class SaveContentPage
{
    public function __construct(private ContentPageRepository $pages) {}

    /** @param array{title: string, slug: string, blocks: list<array{type: string, data: array<string, mixed>}>, status: string} $attributes */
    public function execute(string $tenantId, array $attributes, ?int $pageId = null): ?ContentPage
    {
        if ($pageId !== null && $this->pages->findForTenant($tenantId, $pageId) === null) {
            return null;
        }

        return $this->pages->save(new ContentPage(
            id: $pageId,
            tenantId: $tenantId,
            title: $attributes['title'],
            slug: $attributes['slug'],
            blocks: $attributes['blocks'],
            status: $attributes['status'],
        ));
    }
}
