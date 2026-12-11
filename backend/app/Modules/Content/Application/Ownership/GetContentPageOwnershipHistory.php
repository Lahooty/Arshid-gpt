<?php

declare(strict_types=1);

namespace Modules\Content\Application\Ownership;

use Modules\Content\Application\Page\ContentPageRepository;

final readonly class GetContentPageOwnershipHistory
{
    public function __construct(private ContentPageRepository $pages) {}

    /** @return list<array<string, mixed>> */
    public function execute(string $tenantId, int $pageId): array
    {
        $history = $this->pages->ownershipHistoryForPage($tenantId, $pageId);
        abort_if($history === null, 404, 'Page not found in this account.');

        return $history;
    }
}
