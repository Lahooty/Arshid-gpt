<?php

declare(strict_types=1);

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Infrastructure\EventBus\OutboxRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;

final class ManualReplicationController extends Controller
{
    public function status(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $tenantId = (string) $account->tenant_id;

        return response()->json(['data' => $this->snapshot($tenantId)]);
    }

    public function syncNow(
        Request $request,
        CurrentAccount $accounts,
        OutboxRelay $relay,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ]);

        $tenantId = (string) $account->tenant_id;
        $published = $relay->relayManualForTenant($tenantId, (int) ($validated['limit'] ?? 100));

        DB::table('identity_activity_logs')->insert([
            'tenant_id' => $tenantId,
            'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
            'target_user_id' => null,
            'event_key' => 'integrations.replication.manual_sync',
            'metadata' => json_encode([
                'published' => $published,
                'remaining' => (int) DB::table('outbox_deliveries')
                    ->where('tenant_id', $tenantId)
                    ->where('channel', 'replication')
                    ->where('status', 'manual')
                    ->count(),
            ], JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'created_at' => now(),
        ]);

        return response()->json([
            'data' => [
                'published' => $published,
                ...$this->snapshot($tenantId),
            ],
        ]);
    }

    public function retryFailed(
        Request $request,
        string $deliveryId,
        CurrentAccount $accounts,
        OutboxRelay $relay,
    ): JsonResponse {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        $tenantId = (string) $account->tenant_id;
        $previousAttempts = DB::transaction(function () use ($deliveryId, $tenantId, $request): int {
            $delivery = DB::table('outbox_deliveries')
                ->where('id', $deliveryId)
                ->where('tenant_id', $tenantId)
                ->where('channel', 'replication')
                ->where('status', 'failed')
                ->lockForUpdate()
                ->first();

            abort_if($delivery === null, 404, 'Failed replication delivery not found.');

            DB::table('outbox_deliveries')
                ->where('id', $deliveryId)
                ->update([
                    'status' => 'manual',
                    'attempts' => 0,
                    'available_at' => now(),
                    'last_error' => null,
                    'trigger_source' => 'manual',
                    'updated_at' => now(),
                ]);

            DB::table('identity_activity_logs')->insert([
                'tenant_id' => $tenantId,
                'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
                'target_user_id' => null,
                'event_key' => 'integrations.replication.retry_failed',
                'metadata' => json_encode([
                    'delivery_id' => $deliveryId,
                    'previous_attempts' => (int) $delivery->attempts,
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
                'created_at' => now(),
            ]);

            return (int) $delivery->attempts;
        });

        $published = $relay->relayManualForTenant($tenantId, 1);

        return response()->json([
            'data' => [
                'delivery_id' => $deliveryId,
                'previous_attempts' => $previousAttempts,
                'published' => $published,
                ...$this->snapshot($tenantId),
            ],
        ]);
    }

    /**
     * @return array{pending: int, processing: int, failed: int, last_synced_at: mixed}
     */
    private function snapshot(string $tenantId): array
    {
        $counts = DB::table('outbox_deliveries')
            ->where('tenant_id', $tenantId)
            ->where('channel', 'replication')
            ->selectRaw("SUM(CASE WHEN status = 'manual' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->first();

        return [
            'pending' => (int) ($counts->pending ?? 0),
            'processing' => (int) ($counts->processing ?? 0),
            'failed' => (int) ($counts->failed ?? 0),
            'last_synced_at' => DB::table('outbox_deliveries')
                ->where('tenant_id', $tenantId)
                ->where('channel', 'replication')
                ->where('status', 'published')
                ->max('published_at'),
        ];
    }
}
