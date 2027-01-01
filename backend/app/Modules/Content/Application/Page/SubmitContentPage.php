<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Illuminate\Support\Facades\DB;
use Modules\Content\Domain\Page\ContentPageLifecyclePolicy;

final readonly class SubmitContentPage
{
    public function __construct(
        private ContentPageRepository $pages,
        private ContentPageLifecyclePolicy $lifecycle,
    ) {}

    /** @return array<string, mixed> */
    public function execute(string $tenantId, int $pageId, int $actorUserId): array
    {
        return DB::transaction(function () use ($tenantId, $pageId, $actorUserId): array {
            $page = $this->pages->findForUpdateForTenant($tenantId, $pageId);
            if ($page === null) {
                abort(404, 'Page not found.');
            }
            if (! $this->lifecycle->canSubmit($page->status)) {
                abort(409, 'Only draft content can be submitted. Return rejected content to draft before resubmitting.');
            }

            $now = now();
            $this->pages->updateLifecycleState($pageId, [
                'status' => 'waiting',
                'submitted_at' => $now,
                'review_note' => null,
                'reviewed_by_user_id' => null,
                'reviewed_at' => null,
                'updated_at' => $now,
            ]);
            $this->pages->recordModerationTransition($pageId, $actorUserId, $page->status, 'waiting', null);

            return ['page_id' => $pageId, 'status' => 'waiting'];
        });
    }
}
