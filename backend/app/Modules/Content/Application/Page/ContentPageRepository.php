<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Modules\Content\Domain\Page\ContentPage;

interface ContentPageRepository
{
    /** @return list<ContentPage> */
    public function listForTenant(string $tenantId): array;

    public function findForTenant(string $tenantId, int $pageId): ?ContentPage;

    public function save(ContentPage $page): ContentPage;

    public function deleteForTenant(string $tenantId, int $pageId): bool;
}
