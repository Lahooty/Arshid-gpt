<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Responsibility\ManageResponsibilities;

final class ResponsibilityController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts, ManageResponsibilities $service): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['responsibilities' => $service->index((string) $account->tenant_id)]);
    }

    public function store(Request $request, CurrentAccount $accounts, ManageResponsibilities $service): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{1,63}$/'],
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'permissions' => ['sometimes', 'array', 'max:200'],
            'permissions.*.key' => ['required', 'string', 'max:201', 'distinct'],
            'permissions.*.effect' => ['required', 'in:allow,deny'],
        ]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['responsibility' => $service->create(
            (string) $account->tenant_id, (int) $request->user()->getAuthIdentifier(), $input,
        )], 201);
    }

    public function assign(Request $request, int $userId, CurrentAccount $accounts, ManageResponsibilities $service): JsonResponse
    {
        $input = $request->validate(['responsibility_id' => ['required', 'integer', 'min:1']]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['assignment' => $service->assign(
            (string) $account->tenant_id, (int) $request->user()->getAuthIdentifier(),
            $userId, (int) $input['responsibility_id'],
        )], 202);
    }

    public function approve(Request $request, int $assignmentId, CurrentAccount $accounts, ManageResponsibilities $service): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['assignment' => $service->approve(
            (string) $account->tenant_id, (int) $request->user()->getAuthIdentifier(), $assignmentId,
        )]);
    }

    public function revoke(Request $request, int $assignmentId, CurrentAccount $accounts, ManageResponsibilities $service): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['assignment' => $service->revoke(
            (string) $account->tenant_id, (int) $request->user()->getAuthIdentifier(), $assignmentId,
        )]);
    }
}
