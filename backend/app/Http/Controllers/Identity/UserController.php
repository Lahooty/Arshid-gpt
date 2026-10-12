<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\ChangeUserGroup;
use Modules\Identity\Application\User\UpdateUserProfile;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Asset\Application\Contracts\UserMediaAssetReference;

final class UserController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'string', 'max:160'],
            'status' => ['sometimes', 'in:active,inactive,suspended,pending'],
            'group_code' => ['sometimes', 'string', 'size:4'],
            'role_id' => ['sometimes', 'integer', 'min:1'],
            'joined_from' => ['sometimes', 'date'],
            'joined_to' => ['sometimes', 'date'],
            'sort' => ['sometimes', 'in:name,joined_at,email'],
            'direction' => ['sometimes', 'in:asc,desc'],
        ]);

        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $members = DB::table('identity_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', (string) $account->tenant_id)
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'u.username',
                'u.group_code',
                'u.status as identity_status',
                'm.status as membership_status',
                'm.created_at as joined_at',
            ]);

        if (isset($validated['q']) && trim($validated['q']) !== '') {
            $term = '%'.addcslashes(trim($validated['q']), '%_\\\\').'%';
            $members->where(static function ($query) use ($term): void {
                $query->where('u.name', 'like', $term)
                    ->orWhere('u.email', 'like', $term)
                    ->orWhere('u.username', 'like', $term);
            });
        }
        if (isset($validated['status'])) {
            $members->where('m.status', $validated['status']);
        }
        if (isset($validated['group_code'])) {
            $members->where('u.group_code', $validated['group_code']);
        }
        if (isset($validated['joined_from'])) {
            $members->whereDate('m.created_at', '>=', $validated['joined_from']);
        }
        if (isset($validated['joined_to'])) {
            $members->whereDate('m.created_at', '<=', $validated['joined_to']);
        }
        if (isset($validated['role_id'])) {
            $members->whereExists(static function ($query) use ($validated, $account): void {
                $query->selectRaw('1')
                    ->from('identity_user_groups as ug')
                    ->join('identity_group_roles as gr', 'gr.group_id', '=', 'ug.group_id')
                    ->join('identity_roles as r', 'r.id', '=', 'gr.role_id')
                    ->whereColumn('ug.membership_id', 'm.id')
                    ->where('r.id', $validated['role_id'])
                    ->where('r.tenant_id', (string) $account->tenant_id);
            });
        }

        $sortColumn = match ($validated['sort'] ?? 'name') {
            'joined_at' => 'm.created_at',
            'email' => 'u.email',
            default => 'u.name',
        };

        $members->orderBy($sortColumn, $validated['direction'] ?? 'asc')->orderBy('u.id');

        return response()->json($members->paginate((int) ($validated['per_page'] ?? 25))->withQueryString());
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $group = GroupCode::tryFrom((string) $user->getAttribute('group_code'));

        return response()->json([
            'user' => $user,
            'workspace' => $group === null ? null : [
                'key' => $group->workspaceKey(),
                'group_code' => $group->value,
            ],
        ]);
    }

    public function passwordPolicy(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        $configuredLength = $account === null ? null : DB::table('identity_settings')
            ->where('tenant_id', (string) $account->tenant_id)
            ->where('key', 'password_min_length')
            ->value('value');
        $minimumLength = max(8, min(128, (int) (json_decode((string) $configuredLength, true) ?? 8)));

        return response()->json([
            'min_length' => $minimumLength,
            'requires_letter' => true,
            'requires_number' => true,
            'requires_symbol' => true,
        ]);
    }

    public function changePassword(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        $configuredLength = $account === null ? null : DB::table('identity_settings')
            ->where('tenant_id', (string) $account->tenant_id)
            ->where('key', 'password_min_length')
            ->value('value');
        $minimumLength = max(8, min(128, (int) (json_decode((string) $configuredLength, true) ?? 8)));

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min($minimumLength)->letters()->numbers()->symbols(),
            ],
        ]);

        $user = $request->user();
        abort_unless(Hash::check($validated['current_password'], (string) $user->getAuthPassword()), 422, 'رمز فعلی صحیح نیست.');

        $user->forceFill(['password' => $validated['password']])->save();
        if ($account !== null && DB::getSchemaBuilder()->hasTable('identity_activity_logs')) {
            DB::table('identity_activity_logs')->insert([
                'tenant_id' => (string) $account->tenant_id,
                'actor_user_id' => (int) $user->getAuthIdentifier(),
                'target_user_id' => (int) $user->getAuthIdentifier(),
                'event_key' => 'identity.auth.password_changed',
                'metadata' => json_encode([], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        }

        return response()->json(['status' => 'password_updated']);
    }

    public function changeGroup(Request $request, int $userId, ChangeUserGroup $changeGroup): JsonResponse
    {
        $validated = $request->validate([
            'group_code' => ['required', 'string', 'size:4'],
        ]);

        $group = GroupCode::tryFrom($validated['group_code']);

        if ($group === null) {
            return response()->json([
                'message' => 'The selected group code is invalid.',
            ], 422);
        }

        $user = $changeGroup->execute($request->user(), $userId, $group);
        $currentGroup = GroupCode::tryFrom((string) $user->getAttribute('group_code'));

        return response()->json([
            'user' => $user,
            'workspace' => $currentGroup === null ? null : [
                'key' => $currentGroup->workspaceKey(),
                'group_code' => $currentGroup->value,
            ],
        ]);
    }

    public function update(Request $request, UpdateUserProfile $profile): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
        ]);

        return response()->json([
            'user' => $profile->execute($request->user(), $validated['name']),
        ]);
    }

    public function updateProfileMedia(Request $request, string $kind, CurrentAccount $accounts, UserMediaAssetReference $media): JsonResponse
    {
        abort_unless(in_array($kind, ['avatar', 'cover'], true), 404, 'Profile media kind not found.');
        $validated = $request->validate(['asset_id' => ['nullable', 'integer', 'min:1']]);
        $user = $request->user();
        $account = $accounts->forUser((int) $user->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');
        $assetId = isset($validated['asset_id']) ? (int) $validated['asset_id'] : null;
        if ($assetId !== null) {
            $media->findOwnedImage((string) $account->tenant_id, (int) $user->getAuthIdentifier(), $assetId);
        }
        $column = $kind === 'avatar' ? 'avatar_media_asset_id' : 'cover_media_asset_id';
        $user->forceFill([$column => $assetId])->save();

        return response()->json(['profile_media' => ['kind' => $kind, 'asset_id' => $assetId]]);
    }

}
