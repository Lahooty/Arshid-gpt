<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use RuntimeException;

final class ChangeUserGroup
{
    public function __construct(
        private readonly SidGenerator $sidGenerator,
        private readonly SiteTypeGroupPolicy $siteTypeGroupPolicy,
    ) {}

    public function execute(User $actor, int $targetUserId, GroupCode $newGroup): User
    {
        return DB::transaction(function () use ($actor, $targetUserId, $newGroup): User {
            $actorId = (int) $actor->getAuthIdentifier();
            $actorIsOwner = DB::table('identity_site_owner')->where('user_id', $actorId)->exists();
            abort_unless($actorIsOwner, 403, 'Only the site owner may change a member group.');

            // Site type is a single-installation setting, not a tenant/account context.
            $siteType = DB::table('site_profiles')->where('id', 1)->value('site_type');
            if (
                is_string($siteType)
                && ! in_array($newGroup, [GroupCode::OWNER, GroupCode::SUPER_ADMIN], true)
                && ! $this->siteTypeGroupPolicy->allows($siteType, $newGroup)
            ) {
                abort(422, 'This group is not available for the selected site type.');
            }

            /** @var User|null $target */
            $target = User::query()->whereKey($targetUserId)->lockForUpdate()->first();
            abort_if($target === null || $target->status !== 'active', 404, 'Active user not found.');

            $isOwner = DB::table('identity_site_owner')->where('user_id', $targetUserId)->exists();
            if ($isOwner !== ($newGroup === GroupCode::OWNER)) {
                abort(422, 'The Owner group is immutable and cannot be assigned to another user.');
            }

            $hasSuperAdminAuthority = DB::table('identity_super_admins')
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
            if (! ($createdAt instanceof \DateTimeInterface)) {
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
                'sid' => $this->sidGenerator->generateUnique($username, $newGroup, $createdAt, $changedAt),
                'updated_at' => $changedAt,
            ])->save();

            return $target->refresh();
        });
    }
}
