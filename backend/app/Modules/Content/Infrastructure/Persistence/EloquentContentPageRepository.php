<?php

declare(strict_types=1);

namespace Modules\Content\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Content\Infrastructure\Persistence\Models\StoredContentPage;

final class EloquentContentPageRepository implements ContentPageRepository
{
    public function listForTenant(string $tenantId): array
    {
        return StoredContentPage::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (StoredContentPage $model): ContentPage => $this->toDomain($model))->all();
    }

    public function findForTenant(string $tenantId, int $pageId): ?ContentPage
    {
        $model = StoredContentPage::query()->where('tenant_id', $tenantId)->whereKey($pageId)->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function save(ContentPage $page): ContentPage
    {
        $model = $page->id === null
            ? new StoredContentPage
            : StoredContentPage::query()->where('tenant_id', $page->tenantId)->whereKey($page->id)->firstOrFail();
        $model->fill([
            'tenant_id' => $page->tenantId,
            'title' => $page->title,
            'slug' => $page->slug,
            'blocks' => $page->blocks,
            'status' => $page->status,
            'author_user_id' => $page->authorUserId,
            'current_owner_user_id' => $page->currentOwnerUserId,
        ]);
        $model->save();

        return $this->toDomain($model);
    }

    public function transferPageOwnership(string $tenantId, int $pageId, int $newOwnerUserId, int $actorUserId, string $reason): ?array
    {
        $page = StoredContentPage::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($pageId)
            ->lockForUpdate()
            ->first();

        if ($page === null) {
            return null;
        }

        $previousOwnerId = $page->current_owner_user_id ?? $page->author_user_id;
        $previousOwnerId = $previousOwnerId === null ? null : (int) $previousOwnerId;
        if ($previousOwnerId === $newOwnerUserId) {
            return ['previous_owner_user_id' => $previousOwnerId, 'changed' => false];
        }

        DB::table('content_page_ownership_history')->insert([
            'tenant_id' => $tenantId,
            'content_page_id' => $pageId,
            'previous_owner_user_id' => $previousOwnerId,
            'new_owner_user_id' => $newOwnerUserId,
            'transferred_by_user_id' => $actorUserId,
            'reason' => $reason,
            'transferred_at' => now(),
        ]);

        $page->forceFill(['current_owner_user_id' => $newOwnerUserId])->save();

        return ['previous_owner_user_id' => $previousOwnerId, 'changed' => true];
    }

    public function transferOwnershipForUser(string $tenantId, int $departingUserId, int $ownerUserId, int $actorUserId, string $reason): int
    {
        $pages = StoredContentPage::query()
            ->where('tenant_id', $tenantId)
            ->where(static function ($query) use ($departingUserId): void {
                $query->where('current_owner_user_id', $departingUserId)
                    ->orWhere(static function ($fallback) use ($departingUserId): void {
                        $fallback->whereNull('current_owner_user_id')
                            ->where('author_user_id', $departingUserId);
                    });
            })
            ->lockForUpdate()
            ->get();

        $transferred = 0;
        foreach ($pages as $page) {
            $previousOwnerId = $page->current_owner_user_id ?? $page->author_user_id;
            if ((int) $previousOwnerId !== $departingUserId) {
                continue;
            }

            DB::table('content_page_ownership_history')->insert([
                'tenant_id' => $tenantId,
                'content_page_id' => (int) $page->getKey(),
                'previous_owner_user_id' => $departingUserId,
                'new_owner_user_id' => $ownerUserId,
                'transferred_by_user_id' => $actorUserId,
                'reason' => $reason,
                'transferred_at' => now(),
            ]);

            $page->forceFill(['current_owner_user_id' => $ownerUserId])->save();
            $transferred++;
        }

        return $transferred;
    }

    public function deleteForTenant(string $tenantId, int $pageId): bool
    {
        return StoredContentPage::query()->where('tenant_id', $tenantId)->whereKey($pageId)->delete() > 0;
    }

    private function toDomain(StoredContentPage $model): ContentPage
    {
        $rawBlocks = json_decode((string) $model->getRawOriginal('blocks'), true);
        /** @var list<mixed> $blocks */
        $blocks = is_array($rawBlocks) ? array_values($rawBlocks) : [];

        return new ContentPage(
            id: (int) $model->getKey(),
            tenantId: (string) $model->tenant_id,
            title: (string) $model->title,
            slug: (string) $model->slug,
            blocks: $blocks,
            status: (string) $model->status,
            authorUserId: $model->author_user_id === null ? null : (int) $model->author_user_id,
            currentOwnerUserId: $model->current_owner_user_id === null ? null : (int) $model->current_owner_user_id,
        );
    }
}
