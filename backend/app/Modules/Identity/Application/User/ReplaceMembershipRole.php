<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use Illuminate\Support\Facades\DB;

final class ReplaceMembershipRole
{
    /** @return array{user_id: int, role_id: int, role_name: string, previous_role_ids: array<int, int>} */
    public function execute(string $tenantId, int $actorId, int $targetUserId, int $newRoleId, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        return DB::transaction(function () use ($tenantId, $actorId, $targetUserId, $newRoleId, $ipAddress, $userAgent): array {
            $account = DB::table('accounts')->where('tenant_id', $tenantId)->lockForUpdate()->first();
            abort_if($account === null, 404, 'Account not found.');
            abort_if((int) $account->owner_user_id === $targetUserId, 403, 'The account owner role is immutable.');
            abort_if($actorId === $targetUserId, 422, 'You cannot change your own role.');
            abort_if(DB::table('identity_super_admins')->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)->where('status', 'active')->exists(),
                403, 'Super Admin authority cannot be changed through ordinary member role management.');

            $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)->lockForUpdate()->first();
            abort_if($membership === null, 404, 'Membership not found in this account.');
            abort_if($membership->status !== 'active', 409, 'Only an active membership can have its role changed.');

            $role = DB::table('identity_roles')->where('tenant_id', $tenantId)
                ->where('id', $newRoleId)->lockForUpdate()->first();
            abort_if($role === null, 404, 'Role not found in this account.');
            abort_if($role->role_class === 'owner' || (bool) $role->grants_all_permissions, 422,
                'Owner and wildcard roles cannot be assigned to a member.');

            $current = DB::table('identity_membership_roles')->where('tenant_id', $tenantId)
                ->where('membership_id', $membership->id)->first(['role_id']);
            $previousRoleIds = $current !== null
                ? [(int) $current->role_id]
                : DB::table('identity_user_groups as ug')
                    ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
                    ->join('identity_groups as g', 'g.id', '=', 'ug.group_id')
                    ->where('ug.membership_id', $membership->id)->where('g.tenant_id', $tenantId)
                    ->pluck('gr.role_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all();

            if ($current !== null && (int) $current->role_id === $newRoleId) {
                return ['user_id' => $targetUserId, 'role_id' => (int) $role->id, 'role_name' => (string) $role->name, 'previous_role_ids' => $previousRoleIds];
            }

            DB::table('identity_membership_roles')->updateOrInsert(
                ['membership_id' => $membership->id],
                ['tenant_id' => $tenantId, 'role_id' => $newRoleId, 'created_at' => now(), 'updated_at' => now()],
            );
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => $tenantId, 'actor_user_id' => $actorId, 'target_user_id' => $targetUserId,
                'event_key' => 'identity.member.role_replaced',
                'metadata' => json_encode(['previous_role_ids' => $previousRoleIds, 'new_role_id' => $newRoleId,
                    'new_role_name' => (string) $role->name, 'assignment_scope' => 'membership'], JSON_THROW_ON_ERROR),
                'ip_address' => $ipAddress, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
                'created_at' => now(),
            ]);

            return ['user_id' => $targetUserId, 'role_id' => (int) $role->id, 'role_name' => (string) $role->name, 'previous_role_ids' => $previousRoleIds];
        });
    }
}
