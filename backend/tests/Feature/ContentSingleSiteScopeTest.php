<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ContentSingleSiteScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_comments_and_histories_use_installation_wide_schema(): void
    {
        foreach (['content_pages', 'content_page_moderation_history', 'content_page_author_history', 'content_page_ownership_history', 'content_comments', 'content_comment_moderation_history'] as $table) {
            self::assertFalse(Schema::hasColumn($table, 'tenant_id'), $table.' must not be tenant-scoped.');
        }

        $owner = app(BootstrapOwner::class)->execute(
            'Single Site Owner',
            'single-site-content@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $installationKey = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($installationKey, SiteType::PERSONAL);

        $page = $this->actingAs($owner)->postJson('/api/v1/content/pages', [
            'title' => 'Single site content',
            'slug' => 'single-site-content',
            'status' => 'published',
            'blocks' => [['type' => 'text', 'data' => ['body' => 'Published content']]],
        ])->assertCreated();
        $pageId = (int) $page->json('page.id');


        $this->getJson('/api/v1/content/pages')->assertOk()->assertJsonFragment(['id' => $pageId]);
        $this->getJson('/api/v1/content/pages/'.$pageId)->assertOk();
        $this->getJson('/api/v1/content/pages/'.$pageId.'/moderation-history')
            ->assertOk()
            ->assertJsonCount(1, 'history');

        $target = User::factory()->create([
            'name' => 'New Content Owner',
            'username' => 'newcontentowner',
            'status' => 'active',
        ]);
        $this->postJson('/api/v1/content/pages/'.$pageId.'/ownership', [
            'new_owner_user_id' => $target->id,
        ])->assertOk()->assertJsonPath('ownership.new_owner_user_id', (int) $target->id);

        $this->getJson('/api/v1/content/pages/'.$pageId.'/ownership-history')
            ->assertOk()
            ->assertJsonCount(1, 'history')
            ->assertJsonPath('history.0.new_owner_user_id', (int) $target->id);

        $comment = $this->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'A site-wide comment.',
        ])->assertCreated();
        $commentId = (int) $comment->json('comment.id');


        $this->getJson('/api/v1/content/pages/'.$pageId.'/comments')
            ->assertOk()
            ->assertJsonCount(1, 'comments')
            ->assertJsonPath('comments.0.id', $commentId);
        $this->getJson('/api/v1/content/comments/'.$commentId.'/moderation-history')
            ->assertOk()
            ->assertJsonCount(1, 'history');
    }
}
