<?php

declare(strict_types=1);

namespace Modules\Content\Application\Page;

use Modules\Content\Domain\Page\ContentPage;

interface ContentPageRepository
{
    /** @return list<ContentPage> */
    public function listAll(): array;

    public function findById(int $pageId): ?ContentPage;

    /** @return list<ContentPage> */
    public function listForTenant(string $tenantId): array;

    public function findForTenant(string $tenantId, int $pageId): ?ContentPage;

    public function findForUpdateForTenant(string $tenantId, int $pageId): ?ContentPage;

    public function save(ContentPage $page): ContentPage;

    /** @param array<string, mixed> $attributes */
    public function updateLifecycleState(int $pageId, array $attributes): void;

    public function recordAuthorAssignment(int $pageId, int $authorUserId, int $actorUserId): void;

    public function recordModerationTransition(
        int $pageId,
        int $actorUserId,
        string $fromStatus,
        string $toStatus,
        ?string $note,
    ): void;

    /** @return list<array<string, mixed>>|null */
    public function ownershipHistoryForPage(string $tenantId, int $pageId): ?array;

    /** @return array{previous_owner_user_id: int|null, changed: bool}|null */
    public function transferPageOwnership(string $tenantId, int $pageId, int $newOwnerUserId, int $actorUserId, string $reason): ?array;

    public function transferOwnershipForUser(string $tenantId, int $departingUserId, int $ownerUserId, int $actorUserId, string $reason): int;

    public function deleteForTenant(string $tenantId, int $pageId): bool;
}
