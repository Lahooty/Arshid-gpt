<?php

declare(strict_types=1);

namespace Modules\Content\Application\Ownership;

use Illuminate\Support\Facades\DB;
use Modules\Content\Application\Page\ContentPageRepository;

final readonly class TransferContentOwnershipForDepartingMember
{
    public function __construct(private ContentPageRepository $pages) {}

    public function execute(string $tenantId, int $departingUserId, int $ownerUserId, int $actorUserId): int
    {
        if (trim($tenantId) === '' || $departingUserId < 1 || $ownerUserId < 1 || $actorUserId < 1) {
            throw new \InvalidArgumentException('A valid account and user context is required for content ownership transfer.');
        }

        if ($departingUserId === $ownerUserId) {
            throw new \InvalidArgumentException('The account Owner cannot be a departing content owner.');
        }

        return DB::transaction(fn (): int => $this->pages->transferOwnershipForUser(
            $tenantId,
            $departingUserId,
            $ownerUserId,
            $actorUserId,
            'member_deleted',
        ));
    }
}
