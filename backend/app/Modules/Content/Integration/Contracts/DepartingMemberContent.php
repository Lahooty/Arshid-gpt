<?php

declare(strict_types=1);

namespace Modules\Content\Integration\Contracts;

interface DepartingMemberContent
{
    /** @return array{content_pages: int, comments: int} */
    public function deletionImpact(int $userId): array;

    public function transferOwnership(
        string $installationKey,
        int $departingUserId,
        int $ownerUserId,
        int $actorUserId,
    ): int;
}
