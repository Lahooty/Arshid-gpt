<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use Illuminate\Support\Facades\DB;
use Modules\Content\Integration\Events\ContentPagePublished;

final readonly class ReviewContentPage
{
    public function __construct(private EventBus $events) {}

    /** @return array{page_id:int,status:string,review_note:?string,reviewed_at:string} */
    public function execute(string $tenantId, int $pageId, int $actorUserId, string $decision, ?string $note): array
    {
        return DB::transaction(function () use ($tenantId, $pageId, $actorUserId, $decision, $note): array {
            $page = DB::table('content_pages')->where('tenant_id', $tenantId)->where('id', $pageId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if($page === null, 404, 'Page not found.');
            abort_unless($page->status === 'waiting', 409, 'Only content waiting for review can be reviewed.');
            abort_unless(in_array($decision, ['approve', 'reject'], true), 422, 'Invalid review decision.');
            if ($decision === 'reject') abort_if(trim((string) $note) === '', 422, 'A rejection reason is required.');
            $normalizedNote = $note === null ? null : trim($note);
            $status = $decision === 'approve' ? 'published' : 'rejected';
            $now = now();
            DB::table('content_pages')->where('id', $pageId)->update([
                'status' => $status, 'review_note' => $normalizedNote, 'reviewed_by_user_id' => $actorUserId,
                'reviewed_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('content_page_moderation_history')->insert([
                'tenant_id' => $tenantId, 'content_page_id' => $pageId, 'actor_user_id' => $actorUserId,
                'from_status' => 'waiting', 'to_status' => $status, 'note' => $normalizedNote, 'created_at' => $now,
            ]);
            if ($status === 'published') {
                $this->events->publish(new ContentPagePublished(
                    pageId: $pageId, title: (string) $page->title, slug: (string) $page->slug,
                    publishedAt: new \DateTimeImmutable,
                ), $tenantId);
            }
            return ['page_id' => $pageId, 'status' => $status, 'review_note' => $normalizedNote, 'reviewed_at' => $now->toISOString()];
        });
    }
}
