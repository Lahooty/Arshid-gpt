<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Asset\Application\Services\SyncContentPageMediaUsages;
use Modules\Content\Integration\Events\ContentPageDeleted;

final readonly class DeleteContentPage
{
    public function __construct(
        private ContentPageRepository $pages,
        private EventBus $events,
        private SyncContentPageMediaUsages $mediaUsages,
    ) {}

    public function execute(string $tenantId, int $pageId, int $actorUserId): bool
    {
        return DB::transaction(function () use ($tenantId, $pageId, $actorUserId): bool {
            $page = $this->pages->findForTenant($tenantId, $pageId);

            if ($page === null) {
                return false;
            }

            DB::table('content_page_moderation_history')->insert([
                'tenant_id' => $tenantId,
                'content_page_id' => $pageId,
                'actor_user_id' => $actorUserId,
                'from_status' => $page->status,
                'to_status' => 'deleted',
                'note' => null,
                'created_at' => now(),
            ]);

            // Always publish the deletion tombstone. The URL consumer may already
            // hold an identity from an earlier publication, even if the page was
            // unpublished before it was deleted.
            $this->events->publish(
                new ContentPageDeleted($pageId, new DateTimeImmutable('now')),
                $tenantId,
            );
            $this->mediaUsages->removeContentPage($tenantId, $pageId);

            return $this->pages->deleteForTenant($tenantId, $pageId);
        });
    }
}
