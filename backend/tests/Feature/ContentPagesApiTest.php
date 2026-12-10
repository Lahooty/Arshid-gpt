<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Infrastructure\EventBus\IntegrationEventPublished;
use App\Infrastructure\EventBus\OutboxRelay;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ContentPagesApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(string $title = 'About us', string $slug = 'about-us'): array
    {
        return ['title' => $title, 'slug' => $slug, 'blocks' => [
            ['type' => 'hero', 'data' => ['heading' => $title]],
            ['type' => 'text', 'data' => ['body' => 'Structured data']],
        ], 'status' => 'draft'];
    }

    public function test_owner_can_create_read_update_and_delete_structured_page(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Pages Owner', 'pages-owner@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::PERSONAL);
        $created = $this->actingAs($owner)->postJson('/api/v1/content/pages', $this->payload())->assertCreated()->assertJsonPath('page.blocks.0.type', 'hero');
        $id = (int) $created->json('page.id');
        $this->getJson('/api/v1/content/pages')->assertOk()->assertJsonCount(1, 'pages');
        $this->getJson('/api/v1/content/pages/'.$id)->assertOk()->assertJsonPath('page.slug', 'about-us');
        $this->patchJson('/api/v1/content/pages/'.$id, $this->payload('Our team', 'team'))->assertOk()->assertJsonPath('page.title', 'Our team');
        $this->deleteJson('/api/v1/content/pages/'.$id)->assertOk();
        $this->getJson('/api/v1/content/pages/'.$id)->assertNotFound();
    }

    public function test_authenticated_identity_is_recorded_as_page_author_with_assignment_history(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Author Owner', 'author-owner@example.test', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        $response = $this->actingAs($owner)->postJson('/api/v1/content/pages', $this->payload())->assertCreated()
            ->assertJsonPath('page.author_user_id', $owner->id);
        $pageId = (int) $response->json('page.id');

        $this->assertDatabaseHas('content_pages', [
            'id' => $pageId,
            'tenant_id' => $tenantId,
            'author_user_id' => $owner->id,
        ]);
        $this->assertDatabaseHas('content_page_author_history', [
            'tenant_id' => $tenantId,
            'content_page_id' => $pageId,
            'author_user_id' => $owner->id,
            'assigned_by_user_id' => $owner->id,
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/content/pages/'.$pageId, $this->payload('Updated title', 'updated-title'))
            ->assertOk()->assertJsonPath('page.author_user_id', $owner->id);
        self::assertSame(1, DB::table('content_page_author_history')->where('content_page_id', $pageId)->count());
    }

    public function test_member_without_permission_is_denied(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Site Owner', 'pages-denied@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::PERSONAL);
        $member = User::factory()->create();
        DB::table('identity_memberships')->insert(['tenant_id' => (string) $account->tenant_id, 'user_id' => (int) $member->getAuthIdentifier(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($member)->postJson('/api/v1/content/pages', $this->payload())->assertForbidden();
        self::assertDatabaseMissing('content_pages', ['tenant_id' => (string) $account->tenant_id, 'slug' => 'about-us']);
    }

    public function test_explicit_member_permission_allows_create_and_other_accounts_cannot_read_page(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Site Owner', 'pages-allow@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::PERSONAL);
        $member = User::factory()->create();
        DB::table('identity_memberships')->insert(['tenant_id' => (string) $account->tenant_id, 'user_id' => (int) $member->getAuthIdentifier(), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $permissionId = DB::table('identity_permissions')->where('key', 'content.pages.create')->value('id');
        self::assertNotNull($permissionId);
        DB::table('identity_user_permission_overrides')->insert(['tenant_id' => (string) $account->tenant_id, 'user_id' => (int) $member->getAuthIdentifier(), 'permission_id' => (int) $permissionId, 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($member)->postJson('/api/v1/content/pages', $this->payload())->assertCreated();
        $publishedPayload = $this->payload('Unauthorized published page', 'unauthorized-published-page');
        $publishedPayload['status'] = 'published';
        $this->actingAs($member)->postJson('/api/v1/content/pages', $publishedPayload)->assertForbidden();
        $id = (int) DB::table('content_pages')->where('tenant_id', (string) $account->tenant_id)->value('id');

        $other = app(BootstrapOwner::class)->execute('Other Owner', 'pages-other@example.com', 'password', SiteCountryCode::AZ);
        $otherAccount = app(CurrentAccount::class)->forUser((int) $other->getAuthIdentifier());
        self::assertNotNull($otherAccount);
        app(SelectSiteType::class)->execute((string) $otherAccount->tenant_id, SiteType::PERSONAL);
        $this->actingAs($other)->getJson('/api/v1/content/pages/'.$id)->assertNotFound();
        $this->actingAs($other)->patchJson('/api/v1/content/pages/'.$id, $this->payload('Hijack', 'hijack'))->assertNotFound();
        $this->actingAs($other)->deleteJson('/api/v1/content/pages/'.$id)->assertNotFound();
    }

    public function test_duplicate_slug_and_non_structured_blocks_are_rejected(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Validation Owner', 'pages-validation@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::PERSONAL);
        $this->actingAs($owner)->postJson('/api/v1/content/pages', $this->payload())->assertCreated();
        $this->postJson('/api/v1/content/pages', $this->payload('Duplicate'))->assertUnprocessable();
        $this->postJson('/api/v1/content/pages', ['title' => 'Bad', 'slug' => 'bad', 'blocks' => '<script/>'])->assertUnprocessable();
    }

    public function test_published_page_is_synchronized_to_url_module_and_replayed_idempotently(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Published Owner', 'pages-published@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        DB::table('replication_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => 'realtime',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $payload = $this->payload('Published page', 'about-us');
        $payload['status'] = 'published';
        $response = $this->actingAs($owner)->postJson('/api/v1/content/pages', $payload)->assertCreated();
        $pageId = (int) $response->json('page.id');
        $this->assertDatabaseHas('content_page_moderation_history', [
            'tenant_id' => $tenantId, 'content_page_id' => $pageId, 'actor_user_id' => $owner->id,
            'from_status' => 'draft', 'to_status' => 'published',
        ]);
        app(OutboxRelay::class)->relay();

        $identity = DB::table('url_identities')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'page')
            ->where('content_id', (string) $pageId)
            ->first();

        self::assertNotNull($identity);
        self::assertSame('about-us', $identity->slug);
        self::assertSame('Published page', $identity->seo_title);
        self::assertSame(1, DB::table('integration_consumer_receipts')
            ->where('consumer', 'url.sync-published-content.v1')
            ->where('tenant_id', $tenantId)
            ->count());

        $message = DB::table('outbox_messages')
            ->where('tenant_id', $tenantId)
            ->where('event_type', 'content.page.published')
            ->first();
        self::assertNotNull($message);

        /** @var array<string, mixed> $eventPayload */
        $eventPayload = json_decode((string) $message->payload, true, 512, JSON_THROW_ON_ERROR);

        Event::dispatch(new IntegrationEventPublished(
            deliveryId: (string) DB::table('outbox_deliveries')
                ->where('outbox_message_id', $message->id)
                ->where('channel', 'replication')
                ->value('id'),
            messageId: (string) $message->id,
            tenantId: $tenantId,
            channel: 'replication',
            eventType: 'content.page.published',
            schemaVersion: 1,
            payload: $eventPayload,
        ));

        self::assertSame(1, DB::table('url_identities')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'page')
            ->where('content_id', (string) $pageId)
            ->count());
        self::assertSame(1, DB::table('integration_consumer_receipts')
            ->where('consumer', 'url.sync-published-content.v1')
            ->where('message_id', $message->id)
            ->count());

        $updatedPayload = $this->payload('Published page revised', 'our-team');
        $updatedPayload['status'] = 'published';
        $this->actingAs($owner)->patchJson('/api/v1/content/pages/'.$pageId, $updatedPayload)->assertOk();
        app(OutboxRelay::class)->relay();

        $updatedIdentity = DB::table('url_identities')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'page')
            ->where('content_id', (string) $pageId)
            ->first();

        self::assertSame('our-team', $updatedIdentity->slug);
        self::assertSame('Published page revised', $updatedIdentity->seo_title);
        self::assertDatabaseHas('url_redirects', [
            'tenant_id' => $tenantId,
            'source_path' => '/about-us/'.$identity->public_id,
            'destination_path' => '/our-team/'.$identity->public_id,
            'status_code' => 301,
        ]);
    }

    public function test_unpublishing_published_page_marks_url_identity_non_indexable(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Unpublish Owner', 'pages-unpublish@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);
        DB::table('replication_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => 'realtime',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $published = $this->payload('Temporary page', 'temporary-page');
        $published['status'] = 'published';
        $response = $this->actingAs($owner)->postJson('/api/v1/content/pages', $published)->assertCreated();
        $pageId = (int) $response->json('page.id');
        app(OutboxRelay::class)->relay();

        $draft = $this->payload('Temporary page', 'temporary-page');
        $this->actingAs($owner)->patchJson('/api/v1/content/pages/'.$pageId, $draft)->assertOk();
        app(OutboxRelay::class)->relay();

        $identity = DB::table('url_identities')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'page')
            ->where('content_id', (string) $pageId)
            ->first();

        self::assertNotNull($identity);
        self::assertFalse((bool) $identity->is_indexable);
        self::assertSame('noindex, nofollow', $identity->robots);
        self::assertSame(2, DB::table('integration_consumer_receipts')
            ->where('consumer', 'url.sync-published-content.v1')
            ->where('tenant_id', $tenantId)
            ->count());
    }

    public function test_content_moderation_lifecycle_records_every_transition_and_preserves_deleted_history(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Moderation Owner', 'moderation-owner@example.test', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        $created = $this->actingAs($owner)->postJson('/api/v1/content/pages', $this->payload('Moderated page', 'moderated-page'))->assertCreated();
        $pageId = (int) $created->json('page.id');

        $this->postJson('/api/v1/content/pages/'.$pageId.'/submit')->assertOk()->assertJsonPath('submission.status', 'waiting');
        $this->patchJson('/api/v1/content/pages/'.$pageId, $this->payload('Cannot edit while pending', 'moderated-page'))->assertStatus(409);
        $this->postJson('/api/v1/content/pages/'.$pageId.'/review', ['decision' => 'reject', 'note' => 'Please revise the introduction.'])
            ->assertOk()->assertJsonPath('review.status', 'rejected');
        $this->postJson('/api/v1/content/pages/'.$pageId.'/submit')->assertStatus(409);
        $this->patchJson('/api/v1/content/pages/'.$pageId, $this->payload('Revised page', 'moderated-page'))
            ->assertOk()->assertJsonPath('page.status', 'draft')->assertJsonPath('page.review_note', null);
        $this->postJson('/api/v1/content/pages/'.$pageId.'/submit')->assertOk()->assertJsonPath('submission.status', 'waiting');
        $this->postJson('/api/v1/content/pages/'.$pageId.'/review', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('review.status', 'published');

        $this->getJson('/api/v1/content/pages/'.$pageId.'/moderation-history')
            ->assertOk()->assertJsonCount(5, 'history')
            ->assertJsonPath('history.1.to_status', 'rejected')
            ->assertJsonPath('history.1.note', 'Please revise the introduction.');

        $this->deleteJson('/api/v1/content/pages/'.$pageId)->assertOk();
        $this->assertSoftDeleted('content_pages', ['tenant_id' => $tenantId, 'id' => $pageId]);
        $this->getJson('/api/v1/content/pages/'.$pageId.'/moderation-history')->assertOk()->assertJsonCount(6, 'history')->assertJsonPath('history.5.to_status', 'deleted');
        self::assertSame(6, DB::table('content_page_moderation_history')->where('tenant_id', $tenantId)->where('content_page_id', $pageId)->count());
    }

    public function test_deleting_published_page_preserves_non_indexable_url_history(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Delete Published Owner', 'pages-delete-published@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);
        DB::table('replication_policies')->insert([
            'tenant_id' => $tenantId,
            'event_type' => '*',
            'mode' => 'realtime',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $published = $this->payload('Deleted page', 'deleted-page');
        $published['status'] = 'published';
        $response = $this->actingAs($owner)->postJson('/api/v1/content/pages', $published)->assertCreated();
        $pageId = (int) $response->json('page.id');
        app(OutboxRelay::class)->relay();

        $this->actingAs($owner)->deleteJson('/api/v1/content/pages/'.$pageId)->assertOk();
        app(OutboxRelay::class)->relay();

        $this->assertSoftDeleted('content_pages', ['tenant_id' => $tenantId, 'id' => $pageId]);
        $identity = DB::table('url_identities')
            ->where('tenant_id', $tenantId)
            ->where('content_type', 'page')
            ->where('content_id', (string) $pageId)
            ->first();

        self::assertNotNull($identity);
        self::assertFalse((bool) $identity->is_indexable);
        self::assertSame('noindex, nofollow', $identity->robots);
        self::assertSame(2, DB::table('integration_consumer_receipts')
            ->where('consumer', 'url.sync-published-content.v1')
            ->where('tenant_id', $tenantId)
            ->count());
    }
}
