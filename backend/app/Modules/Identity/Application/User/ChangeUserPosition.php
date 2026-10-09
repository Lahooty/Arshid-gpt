<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Domain\Authorization\OwnerAuthorizationPolicy;
use Modules\Identity\Domain\Authorization\PositionCode;
use RuntimeException;

final class ChangeUserPosition
{
    public function __construct(
        private readonly CurrentAccount $accounts,
        private readonly OwnerAuthorizationPolicy $ownerPolicy,
        private readonly SidGenerator $sidGenerator,
    ) {}

    public function execute(User $actor, int $targetUserId, PositionCode $newPosition): User
    {
        return DB::transaction(function () use ($actor, $targetUserId, $newPosition): User {
            $account = $this->accounts->forUser((int) $actor->getAuthIdentifier());

            if ($account === null || ! $this->ownerPolicy->isOwner(
                (string) $actor->getAuthIdentifier(),
                (string) $account->owner_user_id,
            )) {
                abort(403, 'Only the site owner may change a member position.');
            }

            $tenantId = (string) $account->tenant_id;
            $isActiveMember = DB::table('identity_memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)
                ->where('status', 'active')
                ->exists();

            if (! $isActiveMember) {
                abort(404, 'Active site member not found.');
            }

            /** @var User|null $target */
            $target = User::query()->whereKey($targetUserId)->lockForUpdate()->first();

            if ($target === null) {
                abort(404, 'User not found.');
            }

            $isOwner = (int) $account->owner_user_id === $targetUserId;

            if ($isOwner !== ($newPosition === PositionCode::OWNER)) {
                throw new RuntimeException('The Owner position is immutable and cannot be assigned to another user.');
            }

            $createdAt = $target->getAttribute('created_at');

            if (! $createdAt instanceof \DateTimeInterface) {
                throw new RuntimeException('The user creation timestamp is required to generate a SID.');
            }

            $changedAt = now();
            $username = (string) $target->getAttribute('username');

            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $username) !== 1) {
                $username = 'user-'.$targetUserId;
            }

            $target->forceFill([
                'username' => $username,
                'position_code' => $newPosition->value,
                'sid' => $this->sidGenerator->generate(
                    $username,
                    $newPosition,
                    $createdAt,
                    $changedAt,
                ),
                'updated_at' => $changedAt,
            ])->save();

            return $target->refresh();
        });
    }
}
