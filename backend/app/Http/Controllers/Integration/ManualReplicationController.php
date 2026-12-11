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
        $this->authorizeInstallation($request, $accounts);
        return response()->json(['data' => $this->snapshot()]);
    }

    public function syncNow(Request $request, CurrentAccount $accounts, OutboxRelay $relay): JsonResponse
    {
        $this->authorizeInstallation($request, $accounts);
        $validated = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:1000']]);
        $published = $relay->relayManualReplication((int) ($validated['limit'] ?? 100));
        $this->audit($request, 'integrations.replication.manual_sync', [
            'published' => $published,
            'remaining' => $this->snapshot()['pending'],
        ]);
        return response()->json(['data' => ['published' => $published, ...$this->snapshot()]]);
    }

    public function retryFailed(
        Request $request,
        string $deliveryId,
        CurrentAccount $accounts,
        OutboxRelay $relay,
    ): JsonResponse {
        $this->authorizeInstallation($request, $accounts);
        $previousAttempts = DB::transaction(function () use ($deliveryId, $request): int {
            $delivery = DB::table('outbox_deliveries')->where('id', $deliveryId)
                ->where('channel', 'replication')->where('status', 'failed')
                ->lockForUpdate()->first();
            abort_if($delivery === null, 404, 'Failed replication delivery not found.');
            DB::table('outbox_deliveries')->where('id', $deliveryId)->update([
                'status' => 'manual',
                'attempts' => 0,
                'available_at' => now(),
                'last_error' => null,
                'trigger_source' => 'manual',
                'updated_at' => now(),
            ]);
            $this->audit($request, 'integrations.replication.retry_failed', [
                'delivery_id' => $deliveryId,
                'previous_attempts' => (int) $delivery->attempts,
            ]);
            return (int) $delivery->attempts;
        });
        $published = $relay->relayManualReplication(1);
        return response()->json(['data' => [
            'delivery_id' => $deliveryId,
            'previous_attempts' => $previousAttempts,
            'published' => $published,
            ...$this->snapshot(),
        ]]);
    }

    /** @return array{pending:int,processing:int,failed:int,last_synced_at:mixed} */
    private function snapshot(): array
    {
        $counts = DB::table('outbox_deliveries')->where('channel', 'replication')
            ->selectRaw("SUM(CASE WHEN status = 'manual' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing")
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->first();
        return [
            'pending' => (int) ($counts->pending ?? 0),
            'processing' => (int) ($counts->processing ?? 0),
            'failed' => (int) ($counts->failed ?? 0),
            'last_synced_at' => DB::table('outbox_deliveries')
                ->where('channel', 'replication')->where('status', 'published')->max('published_at'),
        ];
    }

    private function authorizeInstallation(Request $request, CurrentAccount $accounts): void
    {
        abort_if($accounts->forUser((int) $request->user()->getAuthIdentifier()) === null, 403, 'Account access denied.');
    }

    /** @param array<string, mixed> $metadata */
    private function audit(Request $request, string $eventKey, array $metadata): void
    {
        DB::table('identity_activity_logs')->insert([
            // Legacy audit-log compatibility field; outbox data is installation-wide.
            'tenant_id' => 'primary',
            'actor_user_id' => (int) $request->user()->getAuthIdentifier(),
            'target_user_id' => null,
            'event_key' => $eventKey,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 512),
            'created_at' => now(),
        ]);
    }
}
