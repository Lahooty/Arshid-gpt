<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use Illuminate\Support\Facades\DB;
use Modules\Content\Integration\Events\ContentPageDeleted;
use DateTimeImmutable;

final readonly class DeleteContentPage
{
    public function __construct(
        private ContentPageRepository $pages,
        private EventBus $events,
    ) {
    }

    public function execute(string $tenantId, int $pageId): bool
    {
        return DB::transaction(function () use ($tenantId, $pageId): bool {
            $page = $this->pages->findForTenant($tenantId, $pageId);

            if ($page === null) {
                return false;
            }

            if ($page->status === 'published') {
                $this->events->publish(
                    new ContentPageDeleted($pageId, new DateTimeImmutable),
                    $tenantId,
                );
            }

            return $this->pages->deleteForTenant($tenantId, $pageId);
        });
    }
}
