<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Illuminate\Support\Facades\DB;
use Modules\Content\Domain\Page\ContentPageLifecyclePolicy;

final readonly class SubmitContentPage
{
    public function __construct(private ContentPageLifecyclePolicy $lifecycle) {}

    /** @return array<string, mixed> */
    public function execute(string $tenantId, int $pageId, int $actorUserId): array
    {
        return DB::transaction(function () use ($pageId, $actorUserId): array {
            $page = DB::table('content_pages')->where('id', $pageId)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($page === null) {
                abort(404, 'Page not found.');
            }
            if (! $this->lifecycle->canSubmit((string) $page->status)) {
                abort(409, 'Only draft content can be submitted. Return rejected content to draft before resubmitting.');
            }
            $from = (string) $page->status;
            DB::table('content_pages')->where('id', $pageId)->update([
                'status' => 'waiting', 'submitted_at' => now(), 'review_note' => null,
                'reviewed_by_user_id' => null, 'reviewed_at' => null, 'updated_at' => now(),
            ]);
            DB::table('content_page_moderation_history')->insert([
                'content_page_id' => $pageId, 'actor_user_id' => $actorUserId,
                'from_status' => $from, 'to_status' => 'waiting', 'note' => null, 'created_at' => now(),
            ]);

            return ['page_id' => $pageId, 'status' => 'waiting'];
        });
    }
}
