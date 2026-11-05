<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use App\Infrastructure\EventBus\EventBus;
use Illuminate\Support\Facades\DB;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Content\Integration\Events\ContentPagePublished;

final readonly class SaveContentPage
{
    public function __construct(
        private ContentPageRepository $pages,
        private EventBus $events,
    ) {}

    /** @param array{title: string, slug: string, blocks: list<array{type: string, data: array<string, mixed>}>, status: string} $attributes */
    public function execute(string $tenantId, array $attributes, ?int $pageId = null): ?ContentPage
    {
        return DB::transaction(function () use ($tenantId, $attributes, $pageId): ?ContentPage {
            $previous = $pageId === null ? null : $this->pages->findForTenant($tenantId, $pageId);

            if ($pageId !== null && $previous === null) {
                return null;
            }

            $page = $this->pages->save(new ContentPage(
                id: $pageId,
                tenantId: $tenantId,
                title: $attributes['title'],
                slug: $attributes['slug'],
                blocks: $attributes['blocks'],
                status: $attributes['status'],
            ));

            $becameOrChangedPublished = $page->status === 'published'
                && ($previous === null
                    || $previous->status !== 'published'
                    || $previous->slug !== $page->slug
                    || $previous->title !== $page->title);

            if ($becameOrChangedPublished && $page->id !== null) {
                $this->events->publish(
                    new ContentPagePublished(
                        pageId: $page->id,
                        title: $page->title,
                        slug: $page->slug,
                        publishedAt: new \DateTimeImmutable,
                    ),
                    $tenantId,
                );
            }

            return $page;
        });
    }
}
