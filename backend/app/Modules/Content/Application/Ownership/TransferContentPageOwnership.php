<?php

declare(strict_types=1);

namespace Modules\Content\Application\Ownership;

use Illuminate\Support\Facades\DB;
use Modules\Content\Application\Page\ContentPageRepository;

final readonly class TransferContentPageOwnership
{
    public function __construct(private ContentPageRepository $pages) {}

    /** @return array{page_id: int, previous_owner_user_id: int|null, new_owner_user_id: int} */
    public function execute(string $tenantId, int $pageId, int $newOwnerUserId, int $actorUserId): array
    {
        return DB::transaction(function () use ($tenantId, $pageId, $newOwnerUserId, $actorUserId): array {
            $transfer = $this->pages->transferPageOwnership(
                $tenantId,
                $pageId,
                $newOwnerUserId,
                $actorUserId,
                'manual_transfer',
            );

            abort_if($transfer === null, 404, 'Page not found in this account.');
            abort_unless($transfer['changed'], 409, 'The selected user already owns this page.');

            return [
                'page_id' => $pageId,
                'previous_owner_user_id' => $transfer['previous_owner_user_id'],
                'new_owner_user_id' => $newOwnerUserId,
            ];
        });
    }
}
