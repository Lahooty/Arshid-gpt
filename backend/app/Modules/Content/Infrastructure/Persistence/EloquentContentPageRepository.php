<?php

declare(strict_types=1);

namespace Modules\Content\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Content\Infrastructure\Persistence\Models\StoredContentPage;
use Modules\Identity\Integration\Contracts\UserIdentityLookup;

final class EloquentContentPageRepository implements ContentPageRepository
{
    public function __construct(private readonly UserIdentityLookup $users) {}

    public function listAll(): array
    {
        return StoredContentPage::query()->orderBy('id')->get()
            ->map(fn (StoredContentPage $model): ContentPage => $this->toDomain($model))->all();
    }

    public function findById(int $pageId): ?ContentPage
    {
        $model = StoredContentPage::query()->whereKey($pageId)->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function listForTenant(string $tenantId): array
    {
        return $this->listAll();
    }

    public function findForTenant(string $tenantId, int $pageId): ?ContentPage
    {
        return $this->findById($pageId);
    }

    public function findForUpdateForTenant(string $tenantId, int $pageId): ?ContentPage
    {
        $model = StoredContentPage::query()->whereKey($pageId)->lockForUpdate()->first();

        return $model === null ? null : $this->toDomain($model);
    }

    public function save(ContentPage $page): ContentPage
    {
        $model = $page->id === null
            ? new StoredContentPage
            : StoredContentPage::query()->whereKey($page->id)->firstOrFail();
        $model->fill([
            'title' => $page->title,
            'slug' => $page->slug,
            'blocks' => $page->blocks,
            'status' => $page->status,
            'author_user_id' => $page->authorUserId,
            'current_owner_user_id' => $page->currentOwnerUserId,
            'review_note' => $page->reviewNote,
            'reviewed_by_user_id' => $page->reviewedByUserId,
            'reviewed_at' => $page->reviewedAt,
            'submitted_at' => $page->submittedAt,
        ]);
        $model->save();

        return $this->toDomain($model);
    }

    public function updateLifecycleState(int $pageId, array $attributes): void
    {
        $model = StoredContentPage::query()->whereKey($pageId)->firstOrFail();
        $model->forceFill($attributes)->save();
    }

    public function recordAuthorAssignment(int $pageId, int $authorUserId, int $actorUserId): void
    {
        DB::table('content_page_author_history')->insert([
            'content_page_id' => $pageId,
            'author_user_id' => $authorUserId,
            'assigned_by_user_id' => $actorUserId,
            'assigned_at' => now(),
        ]);
    }

    public function recordModerationTransition(
        int $pageId,
        int $actorUserId,
        string $fromStatus,
        string $toStatus,
        ?string $note,
    ): void {
        DB::table('content_page_moderation_history')->insert([
            'content_page_id' => $pageId,
            'actor_user_id' => $actorUserId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    public function ownershipHistoryForPage(string $tenantId, int $pageId): ?array
    {
        $exists = StoredContentPage::withTrashed()->whereKey($pageId)->exists();
        if (! $exists) {
            return null;
        }

        $rows = DB::table('content_page_ownership_history as h')
            ->where('h.content_page_id', $pageId)
            ->orderBy('h.transferred_at')
            ->orderBy('h.id')
            ->get([
                'h.id',
                'h.previous_owner_user_id',
                'h.new_owner_user_id',
                'h.transferred_by_user_id',
                'h.reason',
                'h.transferred_at',
            ]);

        $userIds = [];
        foreach ($rows as $row) {
            foreach ([$row->previous_owner_user_id, $row->new_owner_user_id, $row->transferred_by_user_id] as $userId) {
                if ($userId !== null) {
                    $userIds[] = (int) $userId;
                }
            }
        }
        $users = $this->users->findMany(array_values(array_unique($userIds)));

        return $rows->map(static function (object $row) use ($users): array {
            return [
                'id' => (int) $row->id,
                'previous_owner_user_id' => $row->previous_owner_user_id === null ? null : (int) $row->previous_owner_user_id,
                'previous_owner_name' => $row->previous_owner_user_id === null ? null : ($users[(int) $row->previous_owner_user_id]['name'] ?? null),
                'previous_owner_username' => $row->previous_owner_user_id === null ? null : ($users[(int) $row->previous_owner_user_id]['username'] ?? null),
                'new_owner_user_id' => (int) $row->new_owner_user_id,
                'new_owner_name' => $users[(int) $row->new_owner_user_id]['name'] ?? null,
                'new_owner_username' => $users[(int) $row->new_owner_user_id]['username'] ?? null,
                'transferred_by_user_id' => (int) $row->transferred_by_user_id,
                'transferred_by_name' => $users[(int) $row->transferred_by_user_id]['name'] ?? null,
                'transferred_by_username' => $users[(int) $row->transferred_by_user_id]['username'] ?? null,
                'reason' => (string) $row->reason,
                'transferred_at' => $row->transferred_at,
            ];
        })->all();
    }

    public function transferPageOwnership(string $tenantId, int $pageId, int $newOwnerUserId, int $actorUserId, string $reason): ?array
    {
        $page = StoredContentPage::withTrashed()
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
        $pages = StoredContentPage::withTrashed()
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
        return StoredContentPage::query()->whereKey($pageId)->delete() > 0;
    }

    private function toDomain(StoredContentPage $model): ContentPage
    {
        $rawBlocks = json_decode((string) $model->getRawOriginal('blocks'), true);
        /** @var list<mixed> $blocks */
        $blocks = is_array($rawBlocks) ? array_values($rawBlocks) : [];

        return new ContentPage(
            id: (int) $model->getKey(),
            title: (string) $model->title,
            slug: (string) $model->slug,
            blocks: $blocks,
            status: (string) $model->status,
            authorUserId: $model->author_user_id === null ? null : (int) $model->author_user_id,
            currentOwnerUserId: $model->current_owner_user_id === null ? null : (int) $model->current_owner_user_id,
            reviewNote: $model->review_note === null ? null : (string) $model->review_note,
            reviewedByUserId: $model->reviewed_by_user_id === null ? null : (int) $model->reviewed_by_user_id,
            reviewedAt: $model->reviewed_at === null ? null : (string) $model->reviewed_at,
            submittedAt: $model->submitted_at === null ? null : (string) $model->submitted_at,
        );
    }
}
