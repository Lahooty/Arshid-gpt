<?php

declare(strict_types=1);

namespace App\Modules\Automation\Infrastructure\Consumers;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

final class CaptureCampaignTrigger
{
    public function handle(IntegrationEventPublished $event): void
    {
        $campaigns = DB::table('automation_campaigns')
            ->where('tenant_id', $event->tenantId)
            ->where('trigger_type', 'event')
            ->where('status', 'active')
            ->orderBy('id')
            ->get(['id', 'version', 'trigger_config']);

        foreach ($campaigns as $campaign) {
            try {
                $trigger = json_decode((string) $campaign->trigger_config, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (! is_array($trigger) || ($trigger['event_type'] ?? null) !== $event->eventType) {
                continue;
            }

            $idempotencyKey = sprintf(
                'event:%s:campaign:%s:version:%d',
                $event->messageId,
                $campaign->id,
                (int) $campaign->version,
            );

            DB::table('automation_campaign_runs')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'tenant_id' => $event->tenantId,
                'campaign_id' => $campaign->id,
                'campaign_version' => (int) $campaign->version,
                'idempotency_key' => $idempotencyKey,
                'scheduled_for' => now(),
                'status' => 'pending',
                'execution_snapshot' => json_encode([
                    'source' => 'integration_event',
                    'message_id' => $event->messageId,
                    'event_type' => $event->eventType,
                    'schema_version' => $event->schemaVersion,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
