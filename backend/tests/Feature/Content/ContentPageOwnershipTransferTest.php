<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ContentPageOwnershipTransferTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function pagePayload(): array
    {
        return [
            'title' => 'Ownership transfer page',
            'slug' => 'ownership-transfer-page',
            'blocks' => [['type' => 'text', 'data' => ['body' => 'Keep original attribution']]],
            'status' => 'published',
        ];
    }

    public function test_owner_can_transfer_current_page_ownership_without_rewriting_original_author(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Page Owner',
            'page-transfer-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        $target = User::factory()->create(['name' => 'New Content Owner']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $target->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $page = $this->actingAs($owner)
            ->postJson('/api/v1/content/pages', $this->pagePayload())
            ->assertCreated();
        $pageId = (int) $page->json('page.id');

        $this->actingAs($owner)
            ->postJson('/api/v1/content/pages/'.$pageId.'/ownership', [
                'new_owner_user_id' => $target->id,
            ])
            ->assertOk()
            ->assertJsonPath('ownership.page_id', $pageId)
            ->assertJsonPath('ownership.previous_owner_user_id', (int) $owner->id)
            ->assertJsonPath('ownership.new_owner_user_id', (int) $target->id);

        $this->assertDatabaseHas('content_pages', [
            'id' => $pageId,
            'tenant_id' => $tenantId,
            'author_user_id' => $owner->id,
            'current_owner_user_id' => $target->id,
        ]);
        $this->assertDatabaseHas('content_page_ownership_history', [
            'tenant_id' => $tenantId,
            'content_page_id' => $pageId,
            'previous_owner_user_id' => $owner->id,
            'new_owner_user_id' => $target->id,
            'transferred_by_user_id' => $owner->id,
            'reason' => 'manual_transfer',
        ]);
        $this->assertDatabaseHas('content_page_author_history', [
            'tenant_id' => $tenantId,
            'content_page_id' => $pageId,
            'author_user_id' => $owner->id,
        ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/content/pages/'.$pageId.'/ownership-history')
            ->assertOk()
            ->assertJsonPath('history.0.previous_owner_name', 'Page Owner')
            ->assertJsonPath('history.0.new_owner_name', 'New Content Owner')
            ->assertJsonPath('history.0.transferred_by_name', 'Page Owner')
            ->assertJsonPath('history.0.reason', 'manual_transfer');

        $this->actingAs($owner)
            ->postJson('/api/v1/content/pages/'.$pageId.'/ownership', [
                'new_owner_user_id' => $target->id,
            ])
            ->assertStatus(409);
        self::assertSame(1, DB::table('content_page_ownership_history')->where('content_page_id', $pageId)->count());
    }

    public function test_transfer_requires_permission_and_rejects_targets_from_another_account(): void
    {
        $ownerA = app(BootstrapOwner::class)->execute(
            'Transfer Tenant A',
            'transfer-tenant-a@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $accountA = app(CurrentAccount::class)->forUser((int) $ownerA->id);
        self::assertNotNull($accountA);
        $tenantA = (string) $accountA->tenant_id;
        app(SelectSiteType::class)->execute($tenantA, SiteType::PERSONAL);

        $page = $this->actingAs($ownerA)
            ->postJson('/api/v1/content/pages', $this->pagePayload())
            ->assertCreated();
        $pageId = (int) $page->json('page.id');

        $unauthorized = User::factory()->create(['name' => 'No Transfer Permission']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantA,
            'user_id' => $unauthorized->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($unauthorized)
            ->postJson('/api/v1/content/pages/'.$pageId.'/ownership', ['new_owner_user_id' => $unauthorized->id])
            ->assertForbidden();

        $ownerB = app(BootstrapOwner::class)->execute(
            'Transfer Tenant B',
            'transfer-tenant-b@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $accountB = app(CurrentAccount::class)->forUser((int) $ownerB->id);
        self::assertNotNull($accountB);
        $targetB = User::factory()->create(['name' => 'Foreign Transfer Target']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => (string) $accountB->tenant_id,
            'user_id' => $targetB->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($ownerA)
            ->postJson('/api/v1/content/pages/'.$pageId.'/ownership', ['new_owner_user_id' => $targetB->id])
            ->assertNotFound();

        $this->assertDatabaseHas('content_pages', [
            'id' => $pageId,
            'current_owner_user_id' => $ownerA->id,
        ]);
    }
}
