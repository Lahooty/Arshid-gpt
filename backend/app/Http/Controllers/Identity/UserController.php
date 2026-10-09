<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\ChangeUserGroup;
use Modules\Identity\Application\User\UpdateUserProfile;
use Modules\Identity\Domain\Authorization\GroupCode;

final class UserController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $members = DB::table('identity_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', (string) $account->tenant_id)
            ->orderBy('u.name')
            ->orderBy('u.id')
            ->select([
                'u.id',
                'u.name',
                'u.email',
                'u.username',
                'u.position_code',
                'u.group_code',
                'u.sid',
                'u.status as identity_status',
                'm.status as membership_status',
                'm.created_at as joined_at',
            ])
            ->paginate((int) ($validated['per_page'] ?? 25));

        return response()->json($members);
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
}
