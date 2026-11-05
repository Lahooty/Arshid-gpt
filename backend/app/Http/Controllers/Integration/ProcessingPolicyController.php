<?php

declare(strict_types=1);

namespace App\\Http\\Controllers\\Integration;

use App\\Http\\Controllers\\Controller;
use App\\Infrastructure\\EventBus\\ProcessingMode;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Identity\\Application\\Account\\CurrentAccount;

final class ProcessingPolicyController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);

        return response()->json([
            'data' => [
                'replication' => $this->policies('replication_policies', $tenantId),
                'notifications' => $this->policies('notification_delivery_policies', $tenantId),
            ],
            'available_modes' => array_map(
                static fn (ProcessingMode $mode): array => [
                    'value' => $mode->value,
                    'interval_seconds' => $mode->intervalInSeconds(),
                    'automatic' => $mode->isAutomaticallyProcessed(),
                    'requires_explicit_trigger' => $mode->requiresExplicitTrigger(),
                ],
                ProcessingMode::cases(),
            ),
        ]);
    }

    public function updateReplication(Request $request, CurrentAccount $accounts): JsonResponse
    {
        return $this->updatePolicy($request, $accounts, 'replication_policies', 'replication');
    }

    public function updateNotifications(Request $request, CurrentAccount $accounts): JsonResponse
    {
        return $this->updatePolicy($request, $accounts, 'notification_delivery_policies', 'notifications');
    }

    private function updatePolicy(
        Request $request,
        CurrentAccount $accounts,
        string $table,
        string $category,
    ): JsonResponse {
        $tenantId = $this->tenantId($request, $accounts);
        $validated = $request->validate([
            'event_type' => ['sometimes', 'string', 'max:191', 'regex:/^(\\*|[a-z][a-z0-9_.-]*)$/'],
            'mode' => ['required', 'string', 'in:'.implode(',', array_map(
                static fn (ProcessingMode $mode): string => $mode->value,
                ProcessingMode::cases(),
            ))],
        ]);

        $eventType = $validated['event_type'] ?? '*';
        $previousMode = DB::table($table)
            ->where('tenant_id', $tenantId)
            ->where('event_type', $eventType)
            ->value('mode');

        DB::transaction(function () use ($table, $tenantId, $eventType, $validated, $request, $category, $previousMode): void {
            DB::table($table)->upsert(
                [[
                    'tenant_id' => $tenantId,
                    'event_type' => $eventType,
                    'mode' => $validated['mode'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]],
                ['tenant_id', 'event_type'],
                ['mode', 'updated_at'],
            );

            DB::table('identity_activity_logs')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
                'target_user_id' => null,
                'event_key' => 'integrations.processing_policy.updated',
                'metadata' => json_encode([
                    'category' => $category,
                    'event_type' => $eventType,
                    'previous_mode' => $previousMode,
                    'new_mode' => $validated['mode'],
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'data' => [
                'category' => $category,
                'event_type' => $eventType,
                'mode' => $validated['mode'],
            ],
        ]);
    }

    /**
     * @return array<int, object>
     */
    private function policies(string $table, string $tenantId): array
    {
        return DB::table($table)
            ->where('tenant_id', $tenantId)
            ->orderByRaw("CASE WHEN event_type = '*' THEN 0 ELSE 1 END")
            ->orderBy('event_type')
            ->get(['event_type', 'mode', 'updated_at'])
            ->all();
    }

    private function tenantId(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->tenant_id;
    }
}
