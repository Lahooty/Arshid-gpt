<?php

declare(strict_types=1);

namespace Modules\Identity\Integration\Contracts;

interface UserIdentityLookup
{
    /** @return array{id: int, name: string, username: string}|null */
    public function findActiveAuthor(int $userId): ?array;

    /**
     * @param list<int> $userIds
     * @return array<int, array{id: int, name: string, username: string, status: string, deleted_at: string|null}>
     */
    public function findMany(array $userIds): array;

    public function findName(int $userId): ?string;
}
