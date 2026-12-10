<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use Illuminate\Support\Facades\DB;
use Modules\Asset\Application\Services\SyncContentPageMediaUsages;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Content\Integration\Events\ContentPagePublished;
use Modules\Content\Integration\Events\ContentPageUnpublished;

final readonly class SaveContentPage
{
    public function __construct(
        private ContentPageRepository $pages,
        private EventBus $events,
        private SyncContentPageMediaUsages $mediaUsages,
        private AuthorizationService $authorization,
    ) {}

    /** @param array{title: string, slug: string, blocks: list<array{type: string, data: array<string, mixed>}>, status: string} $attributes */
    public function execute(string $tenantId, array $attributes, int $actorUserId, ?int $pageId = null): ?ContentPage
    {
        return DB::transaction(function () use ($tenantId, $attributes, $actorUserId, $pageId): ?ContentPage {
            $previous = $pageId === null ? null : $this->pages->findForTenant($tenantId, $pageId);

            if ($pageId !== null && $previous === null) {
                return null;
            }
            if ($attributes['status'] === 'published'
                && ! $this->authorization->allows($tenantId, $actorUserId, 'content.pages.review')) {
                abort(403, 'Only authorized content reviewers can publish pages.');
            }
            if ($previous?->status === 'waiting') {
                abort(409, 'Content cannot be edited while it is waiting for review.');
            }
            if ($previous?->status === 'rejected' && $attributes['status'] !== 'draft') {
                abort(409, 'Rejected content must return to draft before it can be resubmitted.');
            }
            $reopeningRejectedContent = $previous?->status === 'rejected' && $attributes['status'] === 'draft';

            $page = $this->pages->save(new ContentPage(
                id: $pageId,
                tenantId: $tenantId,
                title: $attributes['title'],
                slug: $attributes['slug'],
                blocks: $attributes['blocks'],
                status: $attributes['status'],
                authorUserId: $previous->authorUserId ?? $actorUserId,
                currentOwnerUserId: $previous->currentOwnerUserId ?? $previous->authorUserId ?? $actorUserId,
                reviewNote: $reopeningRejectedContent ? null : $previous?->reviewNote,
                reviewedByUserId: $reopeningRejectedContent ? null : $previous?->reviewedByUserId,
                reviewedAt: $reopeningRejectedContent ? null : $previous?->reviewedAt,
                submittedAt: $reopeningRejectedContent ? null : $previous?->submittedAt,
            ));

            if ($previous === null && $page->status === 'published' && $page->id !== null) {
                DB::table('content_page_moderation_history')->insert([
                    'tenant_id' => $tenantId,
                    'content_page_id' => $page->id,
                    'actor_user_id' => $actorUserId,
                    'from_status' => 'draft',
                    'to_status' => 'published',
                    'note' => null,
                    'created_at' => now(),
                ]);
            }

            if ($previous !== null && $previous->status !== $page->status && $page->id !== null) {
                DB::table('content_page_moderation_history')->insert([
                    'tenant_id' => $tenantId,
                    'content_page_id' => $page->id,
                    'actor_user_id' => $actorUserId,
                    'from_status' => $previous->status,
                    'to_status' => $page->status,
                    'note' => $reopeningRejectedContent ? $previous->reviewNote : null,
                    'created_at' => now(),
                ]);
            }

            if ($page->id !== null) {
                $this->mediaUsages->syncContentPage($tenantId, $page->id, $page->blocks);
            }

            if ($page->id !== null && $page->authorUserId !== null
                && ($previous === null || $previous->authorUserId !== $page->authorUserId)) {
                DB::table('content_page_author_history')->insert([
                    'tenant_id' => $tenantId,
                    'content_page_id' => $page->id,
                    'author_user_id' => $page->authorUserId,
                    'assigned_by_user_id' => $actorUserId,
                    'assigned_at' => now(),
                ]);
            }

            if ($page->id !== null && $page->status === 'published'
                && ($previous === null
                    || $previous->status !== 'published'
                    || $previous->slug !== $page->slug
                    || $previous->title !== $page->title)) {
                $this->events->publish(
                    new ContentPagePublished(
                        pageId: $page->id,
                        title: $page->title,
                        slug: $page->slug,
                        publishedAt: new \DateTimeImmutable,
                    ),
                    $tenantId,
                );
            } elseif ($page->id !== null && $previous?->status === 'published' && $page->status === 'draft') {
                $this->events->publish(
                    new ContentPageUnpublished($page->id, new \DateTimeImmutable),
                    $tenantId,
                );
            }

            return $page;
        });
    }
}
