<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;

final class OwnerPermissionController extends Controller
{
    public function show(
        Request $request,
        int $userId,
        CurrentAccount $accounts,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $tenantId = (string) $account->tenant_id;
        $member = DB::table('identity_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();

        abort_unless($member, 404, 'Active site member not found.');

        $actorUserId = (int) $request->user()->getAuthIdentifier();
        abort_unless(
            $actorUserId === (int) $account->owner_user_id || $actorUserId === $userId,
            403,
            'Only the Owner or the target member may view this delegation.',
        );

        $permission = DB::table('identity_permissions')
            ->where('key', OwnerOnlyPermission::SITE_TYPE_CHANGE)
            ->first();

        abort_if($permission === null, 503, 'Owner-only permission is not configured.');

        $enabled = (int) $account->owner_user_id === $userId
            || DB::table('identity_user_permission_overrides')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('permission_id', $permission->id)
                ->where('effect', 'allow')
                ->exists();

        return response()->json([
            'permission' => OwnerOnlyPermission::SITE_TYPE_CHANGE,
            'user_id' => $userId,
            'enabled' => $enabled,
            'owner_only_grant' => true,
            'can_manage' => (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
            'control_state' => (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier()
                ? 'editable'
                : 'disabled',
        ]);
    }

    public function update(
        Request $request,
        int $userId,
        CurrentAccount $accounts,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        abort_unless(
            (int) $account->owner_user_id === (int) $request->user()->getAuthIdentifier(),
            403,
            'Only the site owner may grant or revoke owner-only permissions.',
        );

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $tenantId = (string) $account->tenant_id;

        abort_if($userId === (int) $account->owner_user_id, 422, 'The owner does not need a delegated grant.');

        $member = DB::table('identity_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->exists();

        abort_unless($member, 404, 'Active site member not found.');

        $permission = DB::table('identity_permissions')
            ->where('key', OwnerOnlyPermission::SITE_TYPE_CHANGE)
            ->first();

        abort_if($permission === null, 503, 'Owner-only permission is not configured.');

        DB::transaction(function () use ($validated, $tenantId, $userId, $permission): void {
            $assignment = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'permission_id' => $permission->id,
                'effect' => 'allow',
                'updated_at' => now(),
            ];

            if ($validated['enabled']) {
                DB::table('identity_user_permission_overrides')->updateOrInsert(
                    [
                        'tenant_id' => $tenantId,
                        'user_id' => $userId,
                        'permission_id' => $permission->id,
                    ],
                    $assignment + ['created_at' => now()],
                );

                return;
            }

            DB::table('identity_user_permission_overrides')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('permission_id', $permission->id)
                ->delete();
        });

        return $this->show($request, $userId, $accounts);
    }
}
