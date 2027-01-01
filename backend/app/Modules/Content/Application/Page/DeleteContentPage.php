<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Asset\Integration\Contracts\ContentPageMediaUsageManager;
use Modules\Content\Integration\Events\ContentPageDeleted;

final readonly class DeleteContentPage
{
    public function __construct(
        private ContentPageRepository $pages,
        private EventBus $events,
        private ContentPageMediaUsageManager $mediaUsages,
    ) {}

    public function execute(string $tenantId, int $pageId, int $actorUserId): bool
    {
        return DB::transaction(function () use ($tenantId, $pageId, $actorUserId): bool {
            $page = $this->pages->findForUpdateForTenant($tenantId, $pageId);

            if ($page === null) {
                return false;
            }

            $this->pages->recordModerationTransition(
                $pageId,
                $actorUserId,
                $page->status,
                'deleted',
                null,
            );

            // Always publish the deletion tombstone. The URL consumer may already
            // hold an identity from an earlier publication, even if the page was
            // unpublished before it was deleted.
            $this->events->publish(
                new ContentPageDeleted($pageId, new DateTimeImmutable('now')));
            $this->mediaUsages->removeContentPage($pageId);

            return $this->pages->deleteForTenant($tenantId, $pageId);
        });
    }
}
