<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\Identity;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Identity\\Domain\\Authorization\\OwnerOnlyPermission;

final class OwnerPermissionController extends Controller
{
    public function show(Request $request, int $userId): JsonResponse
    {
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        $ownerUserId = (int) DB::table('identity_site_owner')
            ->where('site_key', 'primary')
            ->value('user_id');
        abort_if($ownerUserId === 0, 403, 'Site owner is not configured.');

        $targetExists = DB::table('users')
            ->where('id', $userId)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->exists();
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
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        $actorUserId = (int) $request->user()->getAuthIdentifier();
        $enabled = (bool) $validated['enabled'];

        DB::transaction(function () use ($request, $userId, $actorUserId, $enabled, $validated): void {
            $owner = DB::table('identity_site_owner')
                ->where('site_key', 'primary')
                ->lockForUpdate()
                ->first(['user_id']);
            abort_if($owner === null, 403, 'Site owner is not configured.');
            abort_unless(
                (int) $owner->user_id === $actorUserId,
                403,
                'Only the site owner may grant or revoke owner-only permissions.',
            );
            abort_if($userId === (int) $owner->user_id, 422, 'The owner does not need a delegated grant.');

            $target = DB::table('users')
                ->where('id', $userId)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first(['id']);
            abort_if($target === null, 404, 'Active site user not found.');

            $permission = DB::table('identity_permissions')
                ->where('key', OwnerOnlyPermission::SITE_TYPE_CHANGE)
                ->first();
            abort_if($permission === null, 503, 'Owner-only permission is not configured.');

            $key = ['user_id' => $userId, 'permission_id' => $permission->id];
            $existing = DB::table('identity_user_permission_overrides')
                ->where($key)
                ->lockForUpdate()
                ->first(['effect']);
            $wasEnabled = $existing?->effect === 'allow';

            if ($wasEnabled === $enabled) {
                return;
            }

            $now = now();
            if ($enabled) {
                DB::table('identity_user_permission_overrides')->updateOrInsert(
                    $key,
                    $key + ['effect' => 'allow', 'created_at' => $now, 'updated_at' => $now],
                );
            } else {
                DB::table('identity_user_permission_overrides')->where($key)->delete();
            }

            DB::table('identity_authority_audit_events')->insert([
                'actor_user_id' => $actorUserId,
                'subject_user_id' => $userId,
                'event_key' => $enabled ? 'owner_permission.delegated' : 'owner_permission.revoked',
                'details' => json_encode([
                    'permission' => OwnerOnlyPermission::SITE_TYPE_CHANGE,
                    'previous_enabled' => $wasEnabled,
                    'enabled' => $enabled,
                    'reason' => $validated['reason'] ?? null,
                ], JSON_THROW_ON_ERROR),
                'occurred_at' => $now,
                'created_at' => $now,
            ]);
        });

        return $this->show($request, $userId);
    }
}
