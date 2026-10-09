<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\Responsibility\ManageResponsibilities;
use Modules\Identity\Application\Responsibility\ResponsibilityAuditLogger;
use Modules\Identity\Application\Responsibility\ResponsibilityTemplates;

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
            'scope' => ['sometimes', 'array'],
            'scope.mode' => ['required_with:scope', 'in:all,assigned,allowlist'],
            'scope.field' => ['required_if:scope.mode,allowlist', 'nullable', 'string', 'regex:/^[a-zA-Z_][a-zA-Z0-9_.]{0,99}$/'],
            'scope.values' => ['required_if:scope.mode,allowlist', 'nullable', 'array', 'max:500'],
            'constraints' => ['sometimes', 'array'],
            'constraints.max_amount' => ['sometimes', 'numeric', 'min:0'],
            'constraints.max_quantity' => ['sometimes', 'numeric', 'min:0'],
            'constraints.max_discount_percent' => ['sometimes', 'numeric', 'between:0,100'],
            'constraints.allowed_statuses' => ['sometimes', 'array', 'max:100'],
            'constraints.allowed_statuses.*' => ['string', 'max:100'],
            'constraints.expires_at' => ['sometimes', 'date'],
        ]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['responsibility' => $service->create(
            (string) $account->tenant_id, (int) $request->user()->getAuthIdentifier(), $input,
        )], 201);
    }

    public function templates(Request $request, CurrentAccount $accounts, ResponsibilityTemplates $templates): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json([
            'templates' => $templates->index(),
            'system_profiles' => $templates->systemProfiles(),
        ]);
    }

    public function storeTemplate(Request $request, string $templateCode, CurrentAccount $accounts, ManageResponsibilities $service, ResponsibilityTemplates $templates): JsonResponse
    {
        $input = $request->validate([
            'code' => ['sometimes', 'string', 'regex:/^[a-z][a-z0-9_-]{1,63}$/'],
            'name' => ['sometimes', 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'scope' => ['sometimes', 'array'],
            'scope.mode' => ['required_with:scope', 'in:all,assigned,allowlist'],
            'scope.field' => ['required_if:scope.mode,allowlist', 'nullable', 'string', 'regex:/^[a-zA-Z_][a-zA-Z0-9_.]{0,99}$/'],
            'scope.values' => ['required_if:scope.mode,allowlist', 'nullable', 'array', 'max:500'],
            'constraints' => ['sometimes', 'array'],
            'constraints.max_amount' => ['sometimes', 'numeric', 'min:0'],
            'constraints.max_quantity' => ['sometimes', 'numeric', 'min:0'],
            'constraints.max_discount_percent' => ['sometimes', 'numeric', 'between:0,100'],
            'constraints.allowed_statuses' => ['sometimes', 'array', 'max:100'],
            'constraints.allowed_statuses.*' => ['string', 'max:100'],
            'constraints.expires_at' => ['sometimes', 'date'],
        ]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['responsibility' => $service->createFromTemplate(
            (string) $account->tenant_id,
            (int) $request->user()->getAuthIdentifier(),
            $templateCode,
            $input,
            $templates,
        )], 201);
    }

    public function audit(Request $request, CurrentAccount $accounts, ResponsibilityAuditLogger $audit): JsonResponse
    {
        $input = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:200']]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['events' => $audit->list((string) $account->tenant_id, (int) ($input['limit'] ?? 100))]);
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

    public function reject(Request $request, int $assignmentId, CurrentAccount $accounts, ManageResponsibilities $service): JsonResponse
    {
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return response()->json(['assignment' => $service->reject(
            (string) $account->tenant_id,
            (int) $request->user()->getAuthIdentifier(),
            $assignmentId,
            isset($input['reason']) ? (string) $input['reason'] : null,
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
