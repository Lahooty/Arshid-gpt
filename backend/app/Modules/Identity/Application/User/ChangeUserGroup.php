<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\OwnerAuthorizationPolicy;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use Modules\Settings\Application\Site\SiteProfileRepository;
use RuntimeException;

final class ChangeUserGroup
{
    public function __construct(
        private readonly CurrentAccount $accounts,
        private readonly OwnerAuthorizationPolicy $ownerPolicy,
        private readonly SidGenerator $sidGenerator,
        private readonly SiteProfileRepository $siteProfiles,
        private readonly SiteTypeGroupPolicy $siteTypeGroupPolicy,
    ) {}

    public function execute(User $actor, int $targetUserId, GroupCode $newGroup): User
    {
        return DB::transaction(function () use ($actor, $targetUserId, $newGroup): User {
            $account = $this->accounts->forUser((int) $actor->getAuthIdentifier());

            if ($account === null || $this->ownerPolicy->isOwner(
                (string) $actor->getAuthIdentifier(),
                (string) $account->owner_user_id,
            ) === false) {
                abort(403, 'Only the site owner may change a member group.');
            }

            $tenantId = (string) $account->tenant_id;
            $siteProfile = $this->siteProfiles->get($tenantId);

            if (
                $siteProfile !== null
                && ! in_array($newGroup, [GroupCode::OWNER, GroupCode::SUPER_ADMIN], true)
                && ! $this->siteTypeGroupPolicy->allows($siteProfile->siteType->value, $newGroup)
            ) {
                abort(422, 'This group is not available for the selected site type.');
            }
            $isActiveMember = DB::table('identity_memberships')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)
                ->where('status', 'active')
                ->exists();

            if ($isActiveMember === false) {
                abort(404, 'Active site member not found.');
            }

            /** @var User|null $target */
            $target = User::query()->whereKey($targetUserId)->lockForUpdate()->first();

            if ($target === null) {
                abort(404, 'User not found.');
            }

            $isOwner = (int) $account->owner_user_id === $targetUserId;

            if ($isOwner !== ($newGroup === GroupCode::OWNER)) {
                abort(422, 'The Owner group is immutable and cannot be assigned to another user.');
            }

            $hasSuperAdminAuthority = DB::table('identity_super_admins')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)
                ->where('status', 'active')
                ->exists();
            $currentlySuperAdminWorkspace = (string) $target->getAttribute('group_code') === GroupCode::SUPER_ADMIN->value;

            if ($newGroup === GroupCode::SUPER_ADMIN && ! $hasSuperAdminAuthority) {
                abort(422, 'Use the dedicated Owner-controlled Super Admin assignment workflow.');
            }

            if ($currentlySuperAdminWorkspace && $newGroup !== GroupCode::SUPER_ADMIN && $hasSuperAdminAuthority) {
                abort(422, 'Revoke Super Admin authority before changing this workspace code.');
            }

            $createdAt = $target->getAttribute('created_at');

            if (($createdAt instanceof \DateTimeInterface) === false) {
                throw new RuntimeException('The user creation timestamp is required to generate a SID.');
            }

            $changedAt = now();
            $username = (string) $target->getAttribute('username');

            if (preg_match('/^[A-Za-z0-9]{1,64}$/', $username) !== 1) {
                $username = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', $username) ?? '');
                $username = $username !== '' ? substr($username, 0, 52) : 'user'.$targetUserId;
                while (User::query()->where('username', $username)->where('id', '<>', $targetUserId)->exists()) {
                    $username = substr($username, 0, 56).Str::lower(Str::random(6));
                }
            }

            $target->forceFill([
                'username' => $username,
                'group_code' => $newGroup->value,
                'sid' => $this->sidGenerator->generateUnique(
                    $username,
                    $newGroup,
                    $createdAt,
                    $changedAt,
                ),
                'updated_at' => $changedAt,
            ])->save();

            return $target->refresh();
        });
    }
}
