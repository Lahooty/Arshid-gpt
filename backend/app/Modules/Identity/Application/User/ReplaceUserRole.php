<?php

declare(strict_types=1);

namespace Modules\Identity\Application\User;

use Illuminate\Support\Facades\DB;

final class ReplaceUserRole
{
    /** @return array{user_id: int, role_id: int, role_name: string, previous_role_ids: array<int, int>} */
    public function execute(int $actorId, int $targetUserId, int $newRoleId, ?string $ipAddress = null, ?string $userAgent = null): array
    {
        return DB::transaction(function () use ($actorId, $targetUserId, $newRoleId, $ipAddress, $userAgent): array {
            abort_if($actorId === $targetUserId, 422, 'You cannot change your own role.');
            abort_if(DB::table('identity_site_owner')->where('user_id', $targetUserId)->exists(), 403, 'The site owner role is immutable.');
            abort_unless(DB::table('users')->where('id', $targetUserId)->where('status', 'active')->whereNull('deleted_at')->exists(), 404, 'Active user not found.');
            abort_if(DB::table('identity_super_admins')->where('user_id', $targetUserId)->where('status', 'active')->exists(), 403, 'Super Admin authority cannot be changed through ordinary role management.');
            $role = DB::table('identity_roles')->where('id', $newRoleId)->lockForUpdate()->first();
            abort_if($role === null, 404, 'Role not found.');
            abort_if($role->role_class === 'owner' || (bool) $role->grants_all_permissions, 422, 'Owner and wildcard roles cannot be assigned to a user.');
            $previousRoleIds = DB::table('identity_user_roles')->where('user_id', $targetUserId)->pluck('role_id')->map(static fn ($id): int => (int) $id)->all();
            DB::table('identity_user_roles')->where('user_id', $targetUserId)->delete();
            DB::table('identity_user_roles')->insert(['user_id' => $targetUserId, 'role_id' => $newRoleId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('identity_activity_logs')->insert([
                'actor_user_id' => $actorId, 'target_user_id' => $targetUserId, 'event_key' => 'identity.user.role_replaced',
                'metadata' => json_encode(['previous_role_ids' => $previousRoleIds, 'new_role_id' => $newRoleId, 'new_role_name' => (string) $role->name, 'assignment_scope' => 'user'], JSON_THROW_ON_ERROR),
                'ip_address' => $ipAddress, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512), 'created_at' => now(),
            ]);

            return ['user_id' => $targetUserId, 'role_id' => (int) $role->id, 'role_name' => (string) $role->name, 'previous_role_ids' => $previousRoleIds];
        });
    }
}
