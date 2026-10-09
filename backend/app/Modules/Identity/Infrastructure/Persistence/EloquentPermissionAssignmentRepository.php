<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\PermissionAssignmentRepository;
use Modules\Identity\Domain\Authorization\PermissionDecision;

final class EloquentPermissionAssignmentRepository implements PermissionAssignmentRepository
{
    public function roleDecisions(string $tenantId, int $userId): array
    {
        $rows = DB::table('identity_role_permissions')
            ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_role_permissions.permission_id')
            ->join('identity_roles', 'identity_roles.id', '=', 'identity_role_permissions.role_id')
            ->join('identity_group_roles', 'identity_group_roles.role_id', '=', 'identity_role_permissions.role_id')
            ->join('identity_groups', 'identity_groups.id', '=', 'identity_group_roles.group_id')
            ->join('identity_user_groups', 'identity_user_groups.group_id', '=', 'identity_group_roles.group_id')
            ->join('identity_memberships', 'identity_memberships.id', '=', 'identity_user_groups.membership_id')
            ->where('identity_memberships.tenant_id', $tenantId)
            ->where('identity_roles.tenant_id', $tenantId)
            ->where('identity_roles.role_class', '!=', 'owner')
            ->where('identity_groups.tenant_id', $tenantId)
            ->where('identity_memberships.user_id', $userId)
            ->where('identity_memberships.status', 'active')
            ->select('identity_permissions.key', 'identity_role_permissions.effect')
            ->get();

        $decisions = [];

        foreach ($rows as $row) {
            $decision = PermissionDecision::from($row->effect);
            $current = $decisions[$row->key] ?? null;

            $decisions[$row->key] = (
                $current === PermissionDecision::DENY
                || $decision === PermissionDecision::DENY
            )
                ? PermissionDecision::DENY
                : PermissionDecision::ALLOW;
        }

        return $decisions;
    }

    public function userOverrides(string $tenantId, int $userId): array
    {
        return DB::table('identity_user_permission_overrides')
            ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_user_permission_overrides.permission_id')
            ->where('identity_user_permission_overrides.tenant_id', $tenantId)
            ->where('identity_user_permission_overrides.user_id', $userId)
            ->pluck('identity_user_permission_overrides.effect', 'identity_permissions.key')
            ->map(fn (string $effect): PermissionDecision => PermissionDecision::from($effect))
            ->all();
    }

    public function roleGrantsAllPermissions(string $tenantId, int $userId): bool
    {
        return DB::table('identity_roles')
            ->join('identity_group_roles', 'identity_group_roles.role_id', '=', 'identity_roles.id')
            ->join('identity_groups', 'identity_groups.id', '=', 'identity_group_roles.group_id')
            ->join('identity_user_groups', 'identity_user_groups.group_id', '=', 'identity_group_roles.group_id')
            ->join('identity_memberships', 'identity_memberships.id', '=', 'identity_user_groups.membership_id')
            ->where('identity_memberships.tenant_id', $tenantId)
            ->where('identity_roles.tenant_id', $tenantId)
            ->where('identity_roles.role_class', '!=', 'owner')
            ->where('identity_groups.tenant_id', $tenantId)
            ->where('identity_memberships.user_id', $userId)
            ->where('identity_memberships.status', 'active')
            ->where('identity_roles.grants_all_permissions', true)
            ->exists();
    }

    public function userBelongsToTenant(string $tenantId, int $userId): bool
    {
        return DB::table('identity_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();
    }

    public function isOwner(string $tenantId, int $userId): bool
    {
        return DB::table('accounts')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $userId)
            ->where('status', 'active')
            ->exists();
    }
}
