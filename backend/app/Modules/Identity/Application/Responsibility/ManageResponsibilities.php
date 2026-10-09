<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Responsibility;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;
use Modules\Identity\Domain\Authorization\ResponsibilityDefinition;

final class ManageResponsibilities
{
    public function __construct(
        private readonly ResponsibilityAuditLogger $audit,
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function index(string $tenantId): array
    {
        return DB::table('identity_responsibilities')
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get()
            ->map(function (object $item): array {
                $data = (array) $item;
                $data['permissions'] = DB::table('identity_responsibility_permissions')
                    ->join('identity_permissions', 'identity_permissions.id', '=', 'identity_responsibility_permissions.permission_id')
                    ->where('identity_responsibility_permissions.responsibility_id', $item->id)
                    ->orderBy('identity_permissions.key')
                    ->get(['identity_permissions.key', 'identity_responsibility_permissions.effect'])
                    ->map(fn (object $permission): array => ['key' => $permission->key, 'effect' => $permission->effect])
                    ->all();

                return $data;
            })->all();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(string $tenantId, int $actorUserId, array $input): array
    {
        $definition = ResponsibilityDefinition::create(
            (string) $input['code'],
            (string) $input['name'],
            isset($input['description']) ? (string) $input['description'] : null,
        );
        $permissions = $input['permissions'] ?? [];
        $scope = $input['scope'] ?? ['mode' => 'all'];
        $constraints = $input['constraints'] ?? [];
        $origin = ($input['origin'] ?? 'custom') === 'template' ? 'template' : 'custom';

        return DB::transaction(function () use ($tenantId, $actorUserId, $definition, $permissions, $scope, $constraints, $origin): array {
            if (DB::table('identity_responsibilities')->where('tenant_id', $tenantId)->where('code', $definition->code)->exists()) {
                throw ValidationException::withMessages(['code' => ['This responsibility code already exists in this account.']]);
            }

            $keys = array_values(array_unique(array_column($permissions, 'key')));
            $registered = $keys === []
                ? collect()
                : DB::table('identity_permissions')->whereIn('key', $keys)->get(['id', 'key'])->keyBy('key');

            if (count($keys) !== $registered->count()) {
                throw ValidationException::withMessages(['permissions' => ['Every permission must exist in the central permission registry.']]);
            }

            foreach ($permissions as $permission) {
                if (in_array($permission['effect'], ['allow', 'deny'], true) === false) {
                    throw ValidationException::withMessages(['permissions' => ['Permission effect must be allow or deny.']]);
                }
                if (OwnerOnlyPermission::contains((string) $permission['key'])) {
                    throw ValidationException::withMessages(['permissions' => ['Owner-only capabilities cannot be granted through a responsibility.']]);
                }
            }

            $now = now();
            $id = DB::table('identity_responsibilities')->insertGetId([
                'tenant_id' => $tenantId, 'code' => $definition->code, 'name' => $definition->name,
                'description' => $definition->description, 'origin' => $origin, 'status' => 'active',
                'scope' => json_encode($scope, JSON_THROW_ON_ERROR), 'constraints' => json_encode($constraints, JSON_THROW_ON_ERROR),
                'version' => 1, 'created_by_user_id' => $actorUserId, 'updated_by_user_id' => $actorUserId,
                'created_at' => $now, 'updated_at' => $now,
            ]);

            foreach ($permissions as $permission) {
                DB::table('identity_responsibility_permissions')->insert([
                    'responsibility_id' => $id, 'permission_id' => $registered[$permission['key']]->id,
                    'effect' => $permission['effect'], 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $this->audit->record($tenantId, $actorUserId, 'responsibility.created', null, (int) $id, null, [
                'code' => $definition->code, 'origin' => $origin, 'permission_count' => count($permissions),
            ]);

            return (array) DB::table('identity_responsibilities')->where('id', $id)->first();
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createFromTemplate(string $tenantId, int $actorUserId, string $templateCode, array $input, ResponsibilityTemplates $templates): array
    {
        $template = $templates->get($templateCode);

        return $this->create($tenantId, $actorUserId, [
            'code' => (string) ($input['code'] ?? $templateCode),
            'name' => (string) ($input['name'] ?? $template['name']),
            'description' => $input['description'] ?? $template['description'],
            'permissions' => $template['permissions'],
            'scope' => $input['scope'] ?? ['mode' => 'all'],
            'constraints' => $input['constraints'] ?? [],
            'origin' => 'template',
        ]);
    }

    /** @return array<string, mixed> */
    public function assign(string $tenantId, int $actorUserId, int $targetUserId, int $responsibilityId): array
    {
        return DB::transaction(function () use ($tenantId, $actorUserId, $targetUserId, $responsibilityId): array {
            $membership = DB::table('identity_memberships')->where('tenant_id', $tenantId)
                ->where('user_id', $targetUserId)->where('status', 'active')->first();
            abort_if($membership === null, 404, 'Active member not found in this account.');

            $responsibility = DB::table('identity_responsibilities')->where('tenant_id', $tenantId)
                ->where('id', $responsibilityId)->where('status', 'active')->first();
            abort_if($responsibility === null, 404, 'Responsibility not found in this account.');

            $existing = DB::table('identity_membership_responsibilities')->where('membership_id', $membership->id)
                ->where('responsibility_id', $responsibilityId)->lockForUpdate()->first();
            if ($existing !== null && in_array($existing->status, ['pending', 'active'], true)) {
                abort(409, 'This responsibility is already assigned or awaiting approval.');
            }

            $now = now();
            $values = [
                'status' => 'pending', 'assigned_by_user_id' => $actorUserId,
                'approved_by_user_id' => null, 'revoked_by_user_id' => null, 'rejected_by_user_id' => null,
                'assigned_at' => $now, 'approved_at' => null, 'revoked_at' => null, 'rejected_at' => null, 'updated_at' => $now,
            ];

            if ($existing !== null) {
                DB::table('identity_membership_responsibilities')->where('id', $existing->id)->update($values);
                $id = (int) $existing->id;
            } else {
                $id = DB::table('identity_membership_responsibilities')->insertGetId($values + [
                    'membership_id' => $membership->id, 'responsibility_id' => $responsibilityId, 'created_at' => $now,
                ]);
            }

            $this->audit->record($tenantId, $actorUserId, 'responsibility.assigned', $targetUserId, $responsibilityId, $id, ['status' => 'pending']);

            return (array) DB::table('identity_membership_responsibilities')->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> */
    public function approve(string $tenantId, int $approverUserId, int $assignmentId): array
    {
        return DB::transaction(function () use ($tenantId, $approverUserId, $assignmentId): array {
            $assignment = DB::table('identity_membership_responsibilities')
                ->join('identity_memberships', 'identity_memberships.id', '=', 'identity_membership_responsibilities.membership_id')
                ->join('identity_responsibilities', 'identity_responsibilities.id', '=', 'identity_membership_responsibilities.responsibility_id')
                ->where('identity_memberships.tenant_id', $tenantId)
                ->where('identity_responsibilities.tenant_id', $tenantId)
                ->where('identity_membership_responsibilities.id', $assignmentId)
                ->select('identity_membership_responsibilities.*', 'identity_memberships.user_id as subject_user_id', 'identity_memberships.status as membership_status', 'identity_responsibilities.status as responsibility_status')
                ->lockForUpdate()->first();

            abort_if($assignment === null, 404, 'Responsibility assignment not found in this account.');
            abort_unless($assignment->status === 'pending', 409, 'Only pending assignments can be approved.');
            abort_unless($assignment->membership_status === 'active' && $assignment->responsibility_status === 'active', 409, 'Member and responsibility must remain active.');
            abort_if((int) $assignment->assigned_by_user_id === $approverUserId, 403, 'The requester cannot approve their own assignment.');
            abort_unless(DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $approverUserId)->where('status', 'active')->exists(), 403, 'Approver must be an active member of this account.');

            DB::table('identity_membership_responsibilities')->where('id', $assignmentId)->update([
                'status' => 'active', 'approved_by_user_id' => $approverUserId,
                'approved_at' => now(), 'updated_at' => now(),
            ]);

            $this->audit->record($tenantId, $approverUserId, 'responsibility.assignment_approved', (int) $assignment->subject_user_id, (int) $assignment->responsibility_id, $assignmentId);

            return (array) DB::table('identity_membership_responsibilities')->where('id', $assignmentId)->first();
        });
    }

    /** @return array<string, mixed> */
    public function reject(string $tenantId, int $reviewerUserId, int $assignmentId, ?string $reason = null): array
    {
        return DB::transaction(function () use ($tenantId, $reviewerUserId, $assignmentId, $reason): array {
            $assignment = DB::table('identity_membership_responsibilities')
                ->join('identity_memberships', 'identity_memberships.id', '=', 'identity_membership_responsibilities.membership_id')
                ->join('identity_responsibilities', 'identity_responsibilities.id', '=', 'identity_membership_responsibilities.responsibility_id')
                ->where('identity_memberships.tenant_id', $tenantId)
                ->where('identity_responsibilities.tenant_id', $tenantId)
                ->where('identity_membership_responsibilities.id', $assignmentId)
                ->select(
                    'identity_membership_responsibilities.*',
                    'identity_memberships.user_id as subject_user_id',
                )
                ->lockForUpdate()
                ->first();

            abort_if($assignment === null, 404, 'Responsibility assignment not found in this account.');
            abort_unless($assignment->status === 'pending', 409, 'Only pending assignments can be rejected.');
            abort_if((int) $assignment->assigned_by_user_id === $reviewerUserId, 403, 'The requester cannot reject their own assignment.');
            abort_unless(
                DB::table('identity_memberships')
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $reviewerUserId)
                    ->where('status', 'active')
                    ->exists(),
                403,
                'Reviewer must be an active member of this account.',
            );

            DB::table('identity_membership_responsibilities')->where('id', $assignmentId)->update([
                'status' => 'rejected',
                'rejected_by_user_id' => $reviewerUserId,
                'rejected_at' => now(),
                'updated_at' => now(),
            ]);

            $details = $reason === null ? [] : ['reason' => $reason];
            $this->audit->record(
                $tenantId,
                $reviewerUserId,
                'responsibility.assignment_rejected',
                (int) $assignment->subject_user_id,
                (int) $assignment->responsibility_id,
                $assignmentId,
                $details,
            );

            return (array) DB::table('identity_membership_responsibilities')->where('id', $assignmentId)->first();
        });
    }

    /** @return array<string, mixed> */
    public function revoke(string $tenantId, int $actorUserId, int $assignmentId): array
    {
        return DB::transaction(function () use ($tenantId, $actorUserId, $assignmentId): array {
            $assignment = DB::table('identity_membership_responsibilities')
                ->join('identity_memberships', 'identity_memberships.id', '=', 'identity_membership_responsibilities.membership_id')
                ->join('identity_responsibilities', 'identity_responsibilities.id', '=', 'identity_membership_responsibilities.responsibility_id')
                ->where('identity_memberships.tenant_id', $tenantId)
                ->where('identity_responsibilities.tenant_id', $tenantId)
                ->where('identity_membership_responsibilities.id', $assignmentId)
                ->select(
                    'identity_membership_responsibilities.id',
                    'identity_membership_responsibilities.status',
                    'identity_membership_responsibilities.responsibility_id',
                    'identity_memberships.user_id',
                )
                ->lockForUpdate()
                ->first();

            abort_if($assignment === null, 404, 'Responsibility assignment not found in this account.');
            abort_unless(in_array($assignment->status, ['pending', 'active'], true), 409, 'Only pending or active assignments can be revoked.');

            DB::table('identity_membership_responsibilities')->where('id', $assignmentId)->update([
                'status' => 'revoked', 'revoked_by_user_id' => $actorUserId, 'revoked_at' => now(), 'updated_at' => now(),
            ]);

            $this->audit->record($tenantId, $actorUserId, 'responsibility.assignment_revoked', (int) $assignment->user_id, (int) $assignment->responsibility_id, $assignmentId);

            return (array) DB::table('identity_membership_responsibilities')->where('id', $assignmentId)->first();
        });
    }
}
