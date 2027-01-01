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

    /** @return array<string, PermissionDecision> */
    public function roleDecisions(int $userId): array
    {
        $directRoleIds = DB::table('identity_user_roles')
            ->where('user_id', $userId)
            ->pluck('role_id');

        $groupRoleIds = DB::table('identity_user_groups as ug')
            ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
            ->where('ug.user_id', $userId)
            ->pluck('gr.role_id');

        $roleIds = $directRoleIds->merge($groupRoleIds)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($roleIds === []) {
            return [];
        }
        $rows = DB::table('identity_role_permissions')->join('identity_permissions', 'identity_permissions.id', '=', 'identity_role_permissions.permission_id')
            ->whereIn('identity_role_permissions.role_id', $roleIds)->select('identity_permissions.key', 'identity_role_permissions.effect')->get();
        $decisions = [];
        foreach ($rows as $row) {
            $decision = PermissionDecision::from($row->effect);
            $current = $decisions[$row->key] ?? null;
            $decisions[$row->key] = ($current === PermissionDecision::DENY || $decision === PermissionDecision::DENY) ? PermissionDecision::DENY : PermissionDecision::ALLOW;
        }

        return $decisions;
    }

    /** @return list<array{key: string, effect: string, scope: array<string, mixed>, constraints: array<string, mixed>}> */
    public function responsibilityAssignments(int $userId): array
    {
        return DB::table('identity_responsibility_permissions')
            ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_responsibility_permissions.permission_id')
            ->join('identity_user_responsibilities as ur', 'ur.responsibility_id', '=', 'identity_responsibility_permissions.responsibility_id')
            ->join('identity_responsibilities as r', 'r.id', '=', 'ur.responsibility_id')
            ->where('ur.user_id', $userId)->where('ur.status', 'active')->where('r.status', 'active')
            ->select('identity_permissions.key', 'identity_responsibility_permissions.effect', 'r.scope', 'r.constraints')
            ->get()->map(static function (object $row): array {
                return ['key' => (string) $row->key, 'effect' => (string) $row->effect,
                    'scope' => self::decodePolicy($row->scope), 'constraints' => self::decodePolicy($row->constraints)];
            })->all();
    }

    /** @return array<string, PermissionDecision> */
    public function userOverrides(int $userId): array
    {
        return DB::table('identity_user_permission_overrides')
            ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_user_permission_overrides.permission_id')
            ->where('identity_user_permission_overrides.user_id', $userId)
            ->pluck('identity_user_permission_overrides.effect', 'identity_permissions.key')
            ->map(fn (string $effect): PermissionDecision => PermissionDecision::from($effect))
            ->all();
    }

    /** @return array<string, mixed> */
    private static function decodePolicy(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function roleGrantsAllPermissions(int $userId): bool
    {
        $directRoleIds = DB::table('identity_user_roles')
            ->where('user_id', $userId)
            ->pluck('role_id');

        $groupRoleIds = DB::table('identity_user_groups as ug')
            ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
            ->where('ug.user_id', $userId)
            ->pluck('gr.role_id');

        $roleIds = $directRoleIds->merge($groupRoleIds)->unique()->values()->all();

        return $roleIds !== []
            && DB::table('identity_roles')
                ->whereIn('id', $roleIds)
                ->where('role_class', '!=', 'owner')
                ->where('grants_all_permissions', true)
                ->exists();
    }

    public function userExists(int $userId): bool
    {
        return DB::table('users')->where('id', $userId)->where('status', 'active')->whereNull('deleted_at')->exists();
    }

    public function isOwner(int $userId): bool
    {
        return DB::table('identity_site_owner')->where('user_id', $userId)->exists();
    }

    public function isSuperAdmin(int $userId): bool
    {
        return DB::table('identity_super_admins')->where('user_id', $userId)->where('status', 'active')->exists();
    }
}
