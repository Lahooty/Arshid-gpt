<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Domain\Authorization\OwnerOnlyPermission;

final class OwnerPermissionController extends Controller
{
    public function show(Request $request, int $userId): JsonResponse
    {
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        $ownerUserId = (int) DB::table('identity_site_owner')->value('user_id');
        abort_if($ownerUserId === 0, 403, 'Site owner is not configured.');

        $targetExists = DB::table('users')->where('id', $userId)->where('status', 'active')->exists();
        abort_unless($targetExists, 404, 'Active site user not found.');

        abort_unless(
            $actorUserId === $ownerUserId || $actorUserId === $userId,
            403,
            'Only the Owner or the target user may view this delegation.',
        );

        $permission = DB::table('identity_permissions')
            ->where('key', OwnerOnlyPermission::SITE_TYPE_CHANGE)
            ->first();
        abort_if($permission === null, 503, 'Owner-only permission is not configured.');

        $enabled = $ownerUserId === $userId
            || DB::table('identity_user_permission_overrides')
                ->where('user_id', $userId)
                ->where('permission_id', $permission->id)
                ->where('effect', 'allow')
                ->exists();

        return response()->json([
            'permission' => OwnerOnlyPermission::SITE_TYPE_CHANGE,
            'user_id' => $userId,
            'enabled' => $enabled,
            'owner_only_grant' => true,
            'can_manage' => $ownerUserId === $actorUserId,
            'control_state' => $ownerUserId === $actorUserId ? 'editable' : 'disabled',
        ]);
    }

    public function update(Request $request, int $userId): JsonResponse
    {
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        $ownerUserId = (int) DB::table('identity_site_owner')->value('user_id');
        abort_if($ownerUserId === 0, 403, 'Site owner is not configured.');
        abort_unless(
            $ownerUserId === $actorUserId,
            403,
            'Only the site owner may grant or revoke owner-only permissions.',
        );

        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        abort_if($userId === $ownerUserId, 422, 'The owner does not need a delegated grant.');

        $targetExists = DB::table('users')->where('id', $userId)->where('status', 'active')->exists();
        abort_unless($targetExists, 404, 'Active site user not found.');

        $permission = DB::table('identity_permissions')
            ->where('key', OwnerOnlyPermission::SITE_TYPE_CHANGE)
            ->first();
        abort_if($permission === null, 503, 'Owner-only permission is not configured.');

        DB::transaction(function () use ($validated, $userId, $permission): void {
            $key = ['user_id' => $userId, 'permission_id' => $permission->id];

            if ($validated['enabled']) {
                DB::table('identity_user_permission_overrides')->updateOrInsert(
                    $key,
                    $key + ['effect' => 'allow', 'created_at' => now(), 'updated_at' => now()],
                );

                return;
            }

            DB::table('identity_user_permission_overrides')->where($key)->delete();
        });

        return $this->show($request, $userId);
    }
}
