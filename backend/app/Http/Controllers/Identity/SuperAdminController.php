<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\ChangeUserGroup;
use Modules\Identity\Domain\Authorization\GroupCode;

final class SuperAdminController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $admins = DB::table('identity_super_admins')
            ->join('users', 'users.id', '=', 'identity_super_admins.user_id')
            ->where('identity_super_admins.tenant_id', (string) $account->tenant_id)
            ->where('identity_super_admins.status', 'active')
            ->orderBy('users.name')
            ->get([
                'identity_super_admins.user_id',
                'users.name',
                'users.email',
                'identity_super_admins.assigned_by_user_id',
                'identity_super_admins.assigned_at',
            ]);

        return response()->json(['super_admins' => $admins]);
    }

    public function store(
        Request $request,
        int $userId,
        CurrentAccount $accounts,
        ChangeUserGroup $changeGroup,
    ): JsonResponse {
        $input = $request->validate([
            'reason' => ['sometimes', 'string', 'max:1000'],
        ]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');
        abort_unless(
            (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
            403,
            'Only the Owner may assign Super Admin authority.',
        );

        $tenantId = (string) $account->tenant_id;
        abort_if($userId === (int) $account->owner_user_id, 422, 'The Owner cannot be assigned as a Super Admin.');

        $membership = DB::table('identity_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->first();
        abort_if($membership === null, 404, 'Active site member not found.');

        $target = \App\Models\User::query()->find($userId);
        abort_if($target === null, 404, 'User not found.');

        $previousCode = GroupCode::tryFrom((string) $target->getAttribute('group_code'));
        $previousGroupCode = $previousCode === null || in_array($previousCode, [GroupCode::OWNER, GroupCode::SUPER_ADMIN], true)
            ? GroupCode::GUEST->value
            : $previousCode->value;

        DB::transaction(function () use ($request, $userId, $tenantId, $previousGroupCode, $input, $changeGroup): void {
            $existing = DB::table('identity_super_admins')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->status === 'active') {
                abort(409, 'This member is already a Super Admin.');
            }

            $now = now();
            $values = [
                'previous_group_code' => $previousGroupCode,
                'assigned_by_user_id' => (int) $request->user()->getAuthIdentifier(),
                'revoked_by_user_id' => null,
                'status' => 'active',
                'assigned_at' => $now,
                'revoked_at' => null,
                'updated_at' => $now,
            ];

            if ($existing === null) {
                DB::table('identity_super_admins')->insert($values + [
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'created_at' => $now,
                ]);
            } else {
                DB::table('identity_super_admins')->where('id', $existing->id)->update($values);
            }

            $changeGroup->execute($request->user(), $userId, GroupCode::SUPER_ADMIN);

            DB::table('identity_authority_audit_events')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
                'subject_user_id' => $userId,
                'event_key' => 'super_admin.assigned',
                'details' => json_encode([
                    'reason' => $input['reason'] ?? null,
                    'previous_group_code' => $previousGroupCode,
                ], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
                'created_at' => $now,
            ]);
        });

        return response()->json([
            'user_id' => $userId,
            'group_code' => GroupCode::SUPER_ADMIN->value,
            'status' => 'active',
            'authority' => 'super_admin',
        ], 201);
    }

    public function destroy(
        Request $request,
        int $userId,
        CurrentAccount $accounts,
        ChangeUserGroup $changeGroup,
    ): JsonResponse {
        $input = $request->validate([
            'reason' => ['sometimes', 'string', 'max:1000'],
        ]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');
        abort_unless(
            (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
            403,
            'Only the Owner may revoke Super Admin authority.',
        );

        $tenantId = (string) $account->tenant_id;
        $now = now();

        DB::transaction(function () use ($request, $userId, $tenantId, $now, $input, $changeGroup): void {
            $assignment = DB::table('identity_super_admins')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();
            abort_if($assignment === null, 404, 'Active Super Admin assignment not found.');

            $target = \App\Models\User::query()->whereKey($userId)->lockForUpdate()->first();
            abort_if($target === null, 404, 'User not found.');

            DB::table('identity_super_admins')->where('id', $assignment->id)->update([
                'status' => 'revoked',
                'revoked_by_user_id' => (int) $request->user()->getAuthIdentifier(),
                'revoked_at' => $now,
                'updated_at' => $now,
            ]);

            if ((string) $target->getAttribute('group_code') === GroupCode::SUPER_ADMIN->value) {
                $previousCode = GroupCode::tryFrom((string) $assignment->previous_group_code);
                if ($previousCode === null || in_array($previousCode, [GroupCode::OWNER, GroupCode::SUPER_ADMIN], true)) {
                    $previousCode = GroupCode::GUEST;
                }
                $changeGroup->execute($request->user(), $userId, $previousCode);
            }

            DB::table('identity_authority_audit_events')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
                'subject_user_id' => $userId,
                'event_key' => 'super_admin.revoked',
                'details' => json_encode(['reason' => $input['reason'] ?? null], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
                'created_at' => $now,
            ]);
        });

        return response()->json([
            'user_id' => $userId,
            'status' => 'revoked',
            'authority' => 'super_admin',
        ]);
    }
}
