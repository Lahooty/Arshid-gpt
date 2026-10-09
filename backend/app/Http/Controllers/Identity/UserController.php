<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\User\ChangeUserPosition;
use Modules\Identity\Application\User\UpdateUserProfile;
use Modules\Identity\Domain\Authorization\PositionCode;

final class UserController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $position = PositionCode::tryFrom((string) $user->getAttribute('position_code'));

        return response()->json([
            'user' => $user,
            'workspace' => $position === null ? null : [
                'key' => $position->workspaceKey(),
                'position_code' => $position->value,
            ],
        ]);
    }

    public function changePosition(Request $request, int $userId, ChangeUserPosition $changePosition): JsonResponse
    {
        $validated = $request->validate([
            'position_code' => ['required', 'string', 'size:4'],
        ]);

        $position = PositionCode::tryFrom($validated['position_code']);

        if ($position === null) {
            return response()->json([
                'message' => 'The selected position code is invalid.',
            ], 422);
        }

        $user = $changePosition->execute($request->user(), $userId, $position);
        $currentPosition = PositionCode::tryFrom((string) $user->getAttribute('position_code'));

        return response()->json([
            'user' => $user,
            'workspace' => $currentPosition === null ? null : [
                'key' => $currentPosition->workspaceKey(),
                'position_code' => $currentPosition->value,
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
