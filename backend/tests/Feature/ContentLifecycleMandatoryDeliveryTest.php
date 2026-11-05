<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\OutboxMessageWriter;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Content\Integration\Events\ContentPageDeleted;
use Modules\Content\Integration\Events\ContentPagePublished;
use Modules\Content\Integration\Events\ContentPageUnpublished;
use Tests\TestCase;

final class ContentLifecycleMandatoryDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_lifecycle_bypasses_never_only_for_replication(): void
    {
        $tenantId = (string) Str::uuid();

        foreach (['replication_policies', 'notification_delivery_policies'] as $table) {
            DB::table($table)->insert([
                'tenant_id' => $tenantId,
                'event_type' => '*',
                'mode' => 'never',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $events = [
            new ContentPagePublished(100, 'A page', 'a-page', new DateTimeImmutable('now')),
            new ContentPageUnpublished(100, new DateTimeImmutable('now')),
            new ContentPageDeleted(100, new DateTimeImmutable('now')),
        ];

        foreach ($events as $event) {
            DB::transaction(fn () => app(OutboxMessageWriter::class)->record($event, $tenantId));
        }

        $deliveries = DB::table('outbox_deliveries')
            ->where('tenant_id', $tenantId)
            ->orderBy('channel')
            ->get()
            ->groupBy('channel');

        self::assertSame(['published', 'published', 'published'], $deliveries['replication']->pluck('status')->all());
        self::assertSame(['suppressed', 'suppressed', 'suppressed'], $deliveries['notification']->pluck('status')->all());
    }
}
