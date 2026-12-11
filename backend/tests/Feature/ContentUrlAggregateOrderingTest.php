<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Url\Infrastructure\Consumers\SyncPublishedContentUrlIdentity;
use Tests\TestCase;

final class ContentUrlAggregateOrderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_consumer_rejects_later_page_event_until_previous_version_is_applied(): void
    {
        $tenantId = (string) Str::uuid();
        $consumer = app(SyncPublishedContentUrlIdentity::class);

        try {
            $consumer->handle($this->event($tenantId, 'content.page.unpublished', 2, ['page_id' => 55]));
            self::fail('Out-of-order aggregate event must be retried.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Content page lifecycle event arrived out of aggregate order.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('integration_consumer_receipts')->count());

        $consumer->handle($this->event($tenantId, 'content.page.published', 1, [
            'page_id' => 55,
            'title' => 'Ordered page',
            'slug' => 'ordered-page',
        ]));
        $consumer->handle($this->event($tenantId, 'content.page.unpublished', 2, ['page_id' => 55]));

        self::assertDatabaseHas('url_identities', [
            'tenant_id' => $tenantId,
            'content_type' => 'page',
            'content_id' => '55',
            'is_indexable' => false,
        ]);
        self::assertSame(2, DB::table('integration_consumer_aggregate_offsets')
            ->where('tenant_id', $tenantId)
            ->where('aggregate_type', 'content.page')
            ->where('aggregate_id', '55')
            ->value('last_version'));
        self::assertSame(2, DB::table('integration_consumer_receipts')->count());
    }

    public function test_aggregate_offsets_are_isolated_between_tenants(): void
    {
        $firstTenant = (string) Str::uuid();
        $secondTenant = (string) Str::uuid();
        $consumer = app(SyncPublishedContentUrlIdentity::class);

        $consumer->handle($this->event($firstTenant, 'content.page.published', 1, [
            'page_id' => 77,
            'title' => 'First tenant page',
            'slug' => 'first-tenant',
        ]));
        $consumer->handle($this->event($secondTenant, 'content.page.published', 1, [
            'page_id' => 77,
            'title' => 'Second tenant page',
            'slug' => 'second-tenant',
        ]));

        self::assertSame(2, DB::table('url_identities')
            ->where('content_type', 'page')
            ->where('content_id', '77')
            ->count());
        self::assertSame(1, DB::table('integration_consumer_aggregate_offsets')
            ->where('tenant_id', $firstTenant)
            ->value('last_version'));
        self::assertSame(1, DB::table('integration_consumer_aggregate_offsets')
            ->where('tenant_id', $secondTenant)
            ->value('last_version'));
    }

    /** @param array<string, mixed> $payload */
    private function event(string $tenantId, string $eventType, int $version, array $payload): IntegrationEventPublished
    {
        $payload['_aggregate'] = [
            'type' => 'content.page',
            'id' => (string) $payload['page_id'],
            'version' => $version,
        ];

        return new IntegrationEventPublished(
            deliveryId: (string) Str::uuid(),
            messageId: (string) Str::uuid(),
            tenantId: $tenantId,
            channel: 'replication',
            eventType: $eventType,
            schemaVersion: 1,
            payload: $payload,
        );
    }
}
