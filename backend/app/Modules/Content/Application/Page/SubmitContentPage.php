<?php

declare(strict_types=1);

namespace Modules\\Content\\Application\\Page;

use Illuminate\\Support\\Facades\\DB;
use Symfony\\Component\\HttpKernel\\Exception\\HttpException;

final readonly class SubmitContentPage
{
    public function __construct(private ContentPageRepository $pages) {}

    public function execute(string $tenantId, int $pageId, int $actorUserId): array
    {
        return DB::transaction(function () use ($tenantId, $pageId, $actorUserId): array {
            $page = DB::table('content_pages')->where('tenant_id', $tenantId)->where('id', $pageId)->lockForUpdate()->first();
            if ($page === null) abort(404, 'Page not found.');
            if (! in_array($page->status, ['draft', 'rejected'], true)) abort(409, 'Only draft or rejected content can be submitted.');
            $from = (string) $page->status;
            DB::table('content_pages')->where('id', $pageId)->update([
                'status' => 'waiting', 'submitted_at' => now(), 'review_note' => null,
                'reviewed_by_user_id' => null, 'reviewed_at' => null, 'updated_at' => now(),
            ]);
            DB::table('content_page_moderation_history')->insert([
                'tenant_id' => $tenantId, 'content_page_id' => $pageId, 'actor_user_id' => $actorUserId,
                'from_status' => $from, 'to_status' => 'waiting', 'note' => null, 'created_at' => now(),
            ]);
            return ['page_id' => $pageId, 'status' => 'waiting'];
        });
    }
}
