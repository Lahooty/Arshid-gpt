<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Url\Infrastructure\Consumers\SyncPublishedContentUrlIdentity;
use Tests\TestCase;

final class ContentUrlRepublishTest extends TestCase
{
    use RefreshDatabase;

    public function test_republishing_clears_unpublish_noindex_directive(): void
    {
        $tenantId = (string) Str::uuid();
        $consumer = app(SyncPublishedContentUrlIdentity::class);

        $consumer->handle($this->event($tenantId, 'content.page.published', 1, [
            'page_id' => 90,
            'title' => 'Public page',
            'slug' => 'public-page',
        ]));
        $consumer->handle($this->event($tenantId, 'content.page.unpublished', 2, ['page_id' => 90]));
        $consumer->handle($this->event($tenantId, 'content.page.published', 3, [
            'page_id' => 90,
            'title' => 'Public page again',
            'slug' => 'public-page-again',
        ]));

        $identity = DB::table('url_identities')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'page')
            ->where('content_id', '90')
            ->first();

        self::assertNotNull($identity);
        self::assertTrue((bool) $identity->is_indexable);
        self::assertNull($identity->robots);
        self::assertSame('public-page-again', $identity->slug);
    }

    /** @param array<string, mixed> $payload */
    private function event(
        string $tenantId,
        string $eventType,
        int $version,
        array $payload,
    ): IntegrationEventPublished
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
