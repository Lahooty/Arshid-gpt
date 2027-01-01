<?php

declare(strict_types=1);

namespace Modules\Content\Application\Ownership;

use Illuminate\Support\Facades\DB;
use Modules\Content\Integration\Contracts\DepartingMemberContent;

final readonly class DepartingMemberContentService implements DepartingMemberContent
{
    public function __construct(
        private TransferContentOwnershipForDepartingMember $ownershipTransfer,
    ) {}

    public function deletionImpact(int $userId): array
    {
        return [
            'content_pages' => DB::table('content_pages')
                ->where(static function ($query) use ($userId): void {
                    $query->where('current_owner_user_id', $userId)
                        ->orWhere(static function ($fallback) use ($userId): void {
                            $fallback->whereNull('current_owner_user_id')
                                ->where('author_user_id', $userId);
                        });
                })
                ->count(),
            'comments' => DB::table('content_comments')
                ->where('author_user_id', $userId)
                ->whereNull('deleted_at')
                ->count(),
        ];
    }

    public function transferOwnership(
        string $installationKey,
        int $departingUserId,
        int $ownerUserId,
        int $actorUserId,
    ): int {
        return $this->ownershipTransfer->execute(
            $installationKey,
            $departingUserId,
            $ownerUserId,
            $actorUserId,
        );
    }
}
