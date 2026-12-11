<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\OutboxRelay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ContentPageDeleteAfterUnpublishTest extends TestCase
{
    use RefreshDatabase;

    public function test_delete_after_unpublish_still_emits_delete_and_records_url_tombstone(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Lifecycle Owner',
            'lifecycle-delete@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        DB::table('replication_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => 'never',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = [
            'title' => 'Lifecycle page',
            'slug' => 'lifecycle-page',
            'blocks' => [['type' => 'text', 'data' => ['body' => 'Lifecycle']]],
            'status' => 'published',
        ];
        $created = $this->actingAs($owner)->postJson('/api/v1/content/pages', $payload)->assertCreated();
        $pageId = (int) $created->json('page.id');
        app(OutboxRelay::class)->relay();

        $payload['status'] = 'draft';
        $this->actingAs($owner)->patchJson('/api/v1/content/pages/'.$pageId, $payload)->assertOk();
        app(OutboxRelay::class)->relay();

        $this->actingAs($owner)->deleteJson('/api/v1/content/pages/'.$pageId)->assertOk();
        app(OutboxRelay::class)->relay();

        self::assertDatabaseHas('url_content_tombstones', [
            'tenant_id' => $tenantId,
            'content_type' => 'page',
            'content_id' => (string) $pageId,
        ]);
        self::assertSame(3, DB::table('integration_consumer_receipts')
            ->where('consumer', 'url.sync-published-content.v1')
            ->where('tenant_id', $tenantId)
            ->count());
        self::assertDatabaseMissing('content_pages', ['tenant_id' => $tenantId, 'id' => $pageId]);
    }
}
