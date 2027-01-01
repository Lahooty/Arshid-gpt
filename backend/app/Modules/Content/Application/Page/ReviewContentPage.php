<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use Illuminate\Support\Facades\DB;
use Modules\Content\Domain\Page\ContentPageLifecyclePolicy;
use Modules\Content\Integration\Events\ContentPagePublished;

final readonly class ReviewContentPage
{
    public function __construct(
        private EventBus $events,
        private ContentPageLifecyclePolicy $lifecycle,
    ) {}

    /** @return array{page_id:int,status:string,review_note:?string,reviewed_at:string} */
    public function execute(string $tenantId, int $pageId, int $actorUserId, string $decision, ?string $note): array
    {
        return DB::transaction(function () use ($pageId, $actorUserId, $decision, $note): array {
            $page = DB::table('content_pages')->where('id', $pageId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($page === null, 404, 'Page not found.');
            abort_unless($this->lifecycle->canReview((string) $page->status), 409, 'Only content waiting for review can be reviewed.');
            abort_unless($this->lifecycle->isValidReviewDecision($decision), 422, 'Invalid review decision.');
            if ($decision === 'reject') {
                abort_unless($this->lifecycle->hasRejectionReason($note), 422, 'A rejection reason is required.');
            }
            $normalizedNote = $note === null ? null : trim($note);
            $status = $this->lifecycle->statusForDecision($decision);
            $now = now();
            DB::table('content_pages')->where('id', $pageId)->update([
                'status' => $status, 'review_note' => $normalizedNote, 'reviewed_by_user_id' => $actorUserId,
                'reviewed_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('content_page_moderation_history')->insert([
                'content_page_id' => $pageId, 'actor_user_id' => $actorUserId,
                'from_status' => 'waiting', 'to_status' => $status, 'note' => $normalizedNote, 'created_at' => $now,
            ]);
            if ($status === 'published') {
                $this->events->publish(new ContentPagePublished(
                    pageId: $pageId, title: (string) $page->title, slug: (string) $page->slug,
                    publishedAt: new \DateTimeImmutable,
                ));
            }

            return ['page_id' => $pageId, 'status' => $status, 'review_note' => $normalizedNote, 'reviewed_at' => $now->toISOString()];
        });
    }
}
