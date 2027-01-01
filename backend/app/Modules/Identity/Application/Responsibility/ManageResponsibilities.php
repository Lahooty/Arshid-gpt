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
    public function index(): array
    {
        return DB::table('identity_responsibilities')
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
    public function create(int $actorUserId, array $input): array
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

        return DB::transaction(function () use ($actorUserId, $definition, $permissions, $scope, $constraints, $origin): array {
            if (DB::table('identity_responsibilities')->where('code', $definition->code)->exists()) {
                throw ValidationException::withMessages(['code' => ['This responsibility code already exists on this site.']]);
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
                'code' => $definition->code, 'name' => $definition->name,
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

            $this->audit->record($actorUserId, 'responsibility.created', null, (int) $id, null, [
                'code' => $definition->code, 'origin' => $origin, 'permission_count' => count($permissions),
            ]);

            return (array) DB::table('identity_responsibilities')->where('id', $id)->first();
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createFromTemplate(int $actorUserId, string $templateCode, array $input, ResponsibilityTemplates $templates): array
    {
        $template = $templates->get($templateCode);

        return $this->create($actorUserId, [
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
    public function assign(int $actorUserId, int $targetUserId, int $responsibilityId): array
    {
        return DB::transaction(function () use ($actorUserId, $targetUserId, $responsibilityId): array {
            abort_unless(DB::table('users')->where('id', $targetUserId)->where('status', 'active')->exists(), 404, 'User not found.');
            $responsibility = DB::table('identity_responsibilities')->where('id', $responsibilityId)->where('status', 'active')->first();
            abort_if($responsibility === null, 404, 'Responsibility not found.');
            $existing = DB::table('identity_user_responsibilities')->where('user_id', $targetUserId)->where('responsibility_id', $responsibilityId)->lockForUpdate()->first();
            if ($existing !== null && in_array($existing->status, ['pending', 'active'], true)) {
                abort(409, 'This responsibility is already assigned or awaiting approval.');
            }
            $now = now();
            $values = ['status' => 'pending', 'assigned_by_user_id' => $actorUserId, 'approved_by_user_id' => null,
                'revoked_by_user_id' => null, 'rejected_by_user_id' => null, 'assigned_at' => $now, 'approved_at' => null, 'revoked_at' => null, 'rejected_at' => null, 'updated_at' => $now];
            if ($existing !== null) {
                DB::table('identity_user_responsibilities')->where('id', $existing->id)->update($values);
                $id = (int) $existing->id;
            } else {
                $id = DB::table('identity_user_responsibilities')->insertGetId($values + ['user_id' => $targetUserId, 'responsibility_id' => $responsibilityId, 'created_at' => $now]);
            }
            $this->audit->record($actorUserId, 'responsibility.assigned', $targetUserId, $responsibilityId, $id, ['status' => 'pending']);

            return (array) DB::table('identity_user_responsibilities')->where('id', $id)->first();
        });
    }

    /** @return array<string, mixed> */
    public function approve(int $approverUserId, int $assignmentId): array
    {
        return DB::transaction(function () use ($approverUserId, $assignmentId): array {
            $assignment = DB::table('identity_user_responsibilities')->where('id', $assignmentId)->lockForUpdate()->first();
            abort_if($assignment === null, 404, 'Responsibility assignment not found.');
            abort_unless($assignment->status === 'pending', 409, 'Only pending assignments can be approved.');
            abort_unless(DB::table('users')->where('id', $approverUserId)->where('status', 'active')->exists(), 403, 'Approver not found.');
            abort_unless(DB::table('users')->where('id', $assignment->user_id)->where('status', 'active')->exists(), 409, 'The assigned user is no longer active.');
            abort_if((int) $assignment->assigned_by_user_id === $approverUserId, 403, 'The requester cannot approve their own assignment.');
            DB::table('identity_user_responsibilities')->where('id', $assignmentId)->update(['status' => 'active', 'approved_by_user_id' => $approverUserId, 'approved_at' => now(), 'updated_at' => now()]);
            $this->audit->record($approverUserId, 'responsibility.assignment_approved', (int) $assignment->user_id, (int) $assignment->responsibility_id, $assignmentId);

            return (array) DB::table('identity_user_responsibilities')->where('id', $assignmentId)->first();
        });
    }

    /** @return array<string, mixed> */
    public function reject(int $reviewerUserId, int $assignmentId, ?string $reason = null): array
    {
        return DB::transaction(function () use ($reviewerUserId, $assignmentId, $reason): array {
            $assignment = DB::table('identity_user_responsibilities')->where('id', $assignmentId)->lockForUpdate()->first();
            abort_if($assignment === null, 404, 'Responsibility assignment not found.');
            abort_unless($assignment->status === 'pending', 409, 'Only pending assignments can be rejected.');
            abort_if((int) $assignment->assigned_by_user_id === $reviewerUserId, 403, 'The requester cannot reject their own assignment.');
            DB::table('identity_user_responsibilities')->where('id', $assignmentId)->update(['status' => 'rejected', 'rejected_by_user_id' => $reviewerUserId, 'rejected_at' => now(), 'updated_at' => now()]);
            $this->audit->record($reviewerUserId, 'responsibility.assignment_rejected', (int) $assignment->user_id, (int) $assignment->responsibility_id, $assignmentId, $reason === null ? [] : ['reason' => $reason]);

            return (array) DB::table('identity_user_responsibilities')->where('id', $assignmentId)->first();
        });
    }

    /** @return array<string, mixed> */
    public function revoke(int $actorUserId, int $assignmentId): array
    {
        return DB::transaction(function () use ($actorUserId, $assignmentId): array {
            $assignment = DB::table('identity_user_responsibilities')->where('id', $assignmentId)->lockForUpdate()->first();
            abort_if($assignment === null, 404, 'Responsibility assignment not found.');
            abort_unless(in_array($assignment->status, ['pending', 'active'], true), 409, 'Only pending or active assignments can be revoked.');
            DB::table('identity_user_responsibilities')->where('id', $assignmentId)->update(['status' => 'revoked', 'revoked_by_user_id' => $actorUserId, 'revoked_at' => now(), 'updated_at' => now()]);
            $this->audit->record($actorUserId, 'responsibility.assignment_revoked', (int) $assignment->user_id, (int) $assignment->responsibility_id, $assignmentId);

            return (array) DB::table('identity_user_responsibilities')->where('id', $assignmentId)->first();
        });
    }
}
