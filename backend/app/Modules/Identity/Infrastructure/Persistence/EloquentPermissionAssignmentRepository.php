<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\PermissionAssignmentRepository;
use Modules\Identity\Domain\Authorization\PermissionDecision;

final class EloquentPermissionAssignmentRepository implements PermissionAssignmentRepository
{
    public function permissionExists(string $permissionKey): bool
    {
        return DB::table('identity_permissions')->where('key', $permissionKey)->exists();
    }

    public function roleDecisions(string $tenantId, int $userId): array
    {
        $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)
            ->where('user_id', $userId)->where('status', 'active')->first(['id']);
        if ($membership === null) {
            return [];
        }

        $directRoleId = DB::table('identity_membership_roles')->where('tenant_id', $tenantId)
            ->where('membership_id', $membership->id)->value('role_id');
        $roleIds = $directRoleId !== null
            ? [(int) $directRoleId]
            : DB::table('identity_user_groups as ug')
                ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
                ->join('identity_groups as g', 'g.id', '=', 'ug.group_id')
                ->where('ug.membership_id', $membership->id)->where('g.tenant_id', $tenantId)
                ->pluck('gr.role_id')->map(static fn ($id): int => (int) $id)->all();

        if ($roleIds === []) {
            return [];
        }

        $rows = DB::table('identity_role_permissions')
            ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_role_permissions.permission_id')
            ->join('identity_roles', 'identity_roles.id', '=', 'identity_role_permissions.role_id')
            ->whereIn('identity_roles.id', $roleIds)->where('identity_roles.tenant_id', $tenantId)
            ->where('identity_roles.role_class', '!=', 'owner')
            ->select('identity_permissions.key', 'identity_role_permissions.effect')->get();

        $decisions = [];
        foreach ($rows as $row) {
            $decision = PermissionDecision::from($row->effect);
            $current = $decisions[$row->key] ?? null;
            $decisions[$row->key] = ($current === PermissionDecision::DENY || $decision === PermissionDecision::DENY)
                ? PermissionDecision::DENY : PermissionDecision::ALLOW;
        }

        return $decisions;
    }

    public function responsibilityAssignments(string $tenantId, int $userId): array
    {
        return DB::table('identity_responsibility_permissions')
            ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_responsibility_permissions.permission_id')
            ->join('identity_membership_responsibilities', 'identity_membership_responsibilities.responsibility_id', '=', 'identity_responsibility_permissions.responsibility_id')
            ->join('identity_memberships', 'identity_memberships.id', '=', 'identity_membership_responsibilities.membership_id')
            ->join('identity_responsibilities', 'identity_responsibilities.id', '=', 'identity_membership_responsibilities.responsibility_id')
            ->where('identity_memberships.tenant_id', $tenantId)
            ->where('identity_memberships.user_id', $userId)
            ->where('identity_memberships.status', 'active')
            ->where('identity_membership_responsibilities.status', 'active')
            ->where('identity_responsibilities.tenant_id', $tenantId)
            ->where('identity_responsibilities.status', 'active')
            ->select(
                'identity_permissions.key',
                'identity_responsibility_permissions.effect',
                'identity_responsibilities.scope',
                'identity_responsibilities.constraints',
            )
            ->get()
            ->map(static function (object $row): array {
                return [
                    'key' => (string) $row->key,
                    'effect' => (string) $row->effect,
                    'scope' => self::decodePolicy($row->scope),
                    'constraints' => self::decodePolicy($row->constraints),
                ];
            })
            ->all();
    }

    /** @return array<string, mixed>|null */
    private static function decodePolicy(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value)) {
            return ['mode' => 'invalid'];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : ['mode' => 'invalid'];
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
        $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)
            ->where('user_id', $userId)->where('status', 'active')->first(['id']);
        if ($membership === null) {
            return false;
        }

        $directRoleId = DB::table('identity_membership_roles')->where('tenant_id', $tenantId)
            ->where('membership_id', $membership->id)->value('role_id');
        $roleIds = $directRoleId !== null
            ? [(int) $directRoleId]
            : DB::table('identity_user_groups as ug')
                ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
                ->join('identity_groups as g', 'g.id', '=', 'ug.group_id')
                ->where('ug.membership_id', $membership->id)->where('g.tenant_id', $tenantId)
                ->pluck('gr.role_id')->map(static fn ($id): int => (int) $id)->all();

        return $roleIds !== [] && DB::table('identity_roles')->whereIn('id', $roleIds)
            ->where('tenant_id', $tenantId)->where('role_class', '!=', 'owner')
            ->where('grants_all_permissions', true)->exists();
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

    public function isSuperAdmin(string $tenantId, int $userId): bool
    {
        return DB::table('identity_super_admins')
            ->join('identity_memberships', function ($join): void {
                $join->on('identity_memberships.tenant_id', '=', 'identity_super_admins.tenant_id')
                    ->on('identity_memberships.user_id', '=', 'identity_super_admins.user_id');
            })
            ->where('identity_super_admins.tenant_id', $tenantId)
            ->where('identity_super_admins.user_id', $userId)
            ->where('identity_super_admins.status', 'active')
            ->where('identity_memberships.status', 'active')
            ->exists();
    }
}
