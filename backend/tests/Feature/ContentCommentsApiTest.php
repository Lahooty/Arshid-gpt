<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ContentCommentsApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: string, 2: int} */
    private function createPublishedPage(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Comment Owner', $email, 'OwnerPass9!', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        $response = $this->actingAs($owner)->postJson('/api/v1/content/pages', [
            'title' => 'Comments page',
            'slug' => 'comments-page',
            'status' => 'published',
            'blocks' => [['type' => 'text', 'data' => ['body' => 'Public page']]],
        ])->assertCreated();

        return [$owner, $tenantId, (int) $response->json('page.id')];
    }

    public function test_comment_requires_moderation_can_be_revised_and_keeps_full_history_after_delete(): void
    {
        [$owner, $tenantId, $pageId] = $this->createPublishedPage('comments-lifecycle@example.test');

        $created = $this->actingAs($owner)->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => '  First version of the comment  ',
        ])->assertCreated()
            ->assertJsonPath('comment.body', 'First version of the comment')
            ->assertJsonPath('comment.status', 'waiting');
        $commentId = (int) $created->json('comment.id');

        $this->postJson('/api/v1/content/comments/'.$commentId.'/review', [
            'decision' => 'reject',
            'note' => 'Please add more detail.',
        ])->assertOk()->assertJsonPath('review.status', 'rejected');

        $this->patchJson('/api/v1/content/comments/'.$commentId, [
            'body' => 'Revised comment with more detail.',
        ])->assertOk()->assertJsonPath('comment.status', 'waiting');

        $this->postJson('/api/v1/content/comments/'.$commentId.'/review', [
            'decision' => 'approve',
        ])->assertOk()->assertJsonPath('review.status', 'published');

        $this->getJson('/api/v1/content/pages/'.$pageId.'/comments')
            ->assertOk()
            ->assertJsonCount(1, 'comments')
            ->assertJsonPath('comments.0.status', 'published')
            ->assertJsonPath('comments.0.body', 'Revised comment with more detail.');

        $this->getJson('/api/v1/content/comments/'.$commentId.'/moderation-history')
            ->assertOk()
            ->assertJsonCount(4, 'history')
            ->assertJsonPath('history.1.to_status', 'rejected')
            ->assertJsonPath('history.1.note', 'Please add more detail.')
            ->assertJsonPath('history.1.body_snapshot', 'First version of the comment')
            ->assertJsonPath('history.2.from_status', 'rejected')
            ->assertJsonPath('history.2.to_status', 'waiting')
            ->assertJsonPath('history.2.body_snapshot', 'First version of the comment')
            ->assertJsonPath('history.3.body_snapshot', 'Revised comment with more detail.');

        $this->deleteJson('/api/v1/content/comments/'.$commentId)->assertOk();
        $this->getJson('/api/v1/content/comments/'.$commentId.'/moderation-history')
            ->assertOk()
            ->assertJsonCount(5, 'history')
            ->assertJsonPath('history.4.to_status', 'deleted');

        $this->assertSoftDeleted('content_comments', [
            'id' => $commentId,
        ]);
        self::assertSame(5, DB::table('content_comment_moderation_history')

            ->where('comment_reference_id', $commentId)
            ->count());
    }

    public function test_replies_are_limited_to_one_level_and_require_a_published_parent(): void
    {
        [$owner, , $pageId] = $this->createPublishedPage('comments-replies@example.test');

        $parent = $this->actingAs($owner)->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'Parent comment',
        ])->assertCreated();
        $parentId = (int) $parent->json('comment.id');

        $this->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'Cannot reply while parent is waiting',
            'parent_comment_id' => $parentId,
        ])->assertStatus(409);

        $this->postJson('/api/v1/content/comments/'.$parentId.'/review', ['decision' => 'approve'])->assertOk();

        $reply = $this->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'First-level reply',
            'parent_comment_id' => $parentId,
        ])->assertCreated()->assertJsonPath('comment.parent_comment_id', $parentId);
        $replyId = (int) $reply->json('comment.id');

        $this->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'Nested reply is not allowed',
            'parent_comment_id' => $replyId,
        ])->assertStatus(409);

        $this->deleteJson('/api/v1/content/comments/'.$parentId)->assertOk();
        $this->assertSoftDeleted('content_comments', ['id' => $parentId]);
        $this->assertSoftDeleted('content_comments', ['id' => $replyId]);
        $this->getJson('/api/v1/content/comments/'.$replyId.'/moderation-history')
            ->assertOk()
            ->assertJsonPath('history.1.to_status', 'deleted')
            ->assertJsonPath('history.1.note', 'Parent comment deleted.');
    }

    public function test_deactivated_author_is_anonymous_in_display_but_original_identity_is_retained(): void
    {
        [$owner, $tenantId, $pageId] = $this->createPublishedPage('comments-anonymous@example.test');
        $member = User::factory()->create([
            'name' => 'Original Comment Author',
            'username' => 'originalcommentauthor',
            'status' => 'active',
        ]);
        $permissionId = DB::table('identity_permissions')->where('key', 'content.comments.create')->value('id');
        self::assertNotNull($permissionId);
        DB::table('identity_user_permission_overrides')->insert([
            'user_id' => $member->id,
            'permission_id' => (int) $permissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $siteAssetId = DB::table('site_media_assets')->insertGetId([
            'uploaded_by_user_id' => $owner->id,
            'original_name' => 'comment-attachment.jpg',
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'byte_size' => 2048,
            'checksum_sha256' => str_repeat('b', 64),
            'source_checksum_sha256' => str_repeat('b', 64),
            'source_byte_size' => 2048,
            'storage_disk' => 'media_private',
            'original_path' => 'site/comment-attachment.jpg',
            'processing_status' => 'ready',
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $comment = $this->actingAs($member)->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'Keep my words but hide my public identity.',
            'attachment_asset_ids' => [$siteAssetId],
        ])->assertCreated();
        $commentId = (int) $comment->json('comment.id');

        $challenge = $this->actingAs($owner)
            ->postJson('/api/v1/identity/users/'.$member->id.'/deletion-preview')
            ->assertOk()
            ->json('challenge');

        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $challenge['token'],
            'challenge_phrase' => $challenge['phrase'],
            'confirm_impacts' => true,
            'reason' => 'Author requested account deletion.',
        ])->assertOk()->assertJsonPath('member.status', 'deleted');

        $this->actingAs($owner)->getJson('/api/v1/content/pages/'.$pageId.'/comments')
            ->assertOk()
            ->assertJsonPath('comments.0.author_display_name', 'Anonymous User')
            ->assertJsonPath('comments.0.author_identity_deleted', true)
            ->assertJsonPath('comments.0.author_name', 'Original Comment Author')
            ->assertJsonPath('comments.0.author_username', 'originalcommentauthor');

        $this->assertDatabaseHas('site_media_usages', [
            'asset_id' => $siteAssetId,
            'content_type' => 'content_comment',
            'content_id' => (string) $commentId,
        ]);

        $this->actingAs($owner)->getJson('/api/v1/content/comments/'.$commentId.'/moderation-history')
            ->assertOk()
            ->assertJsonPath('history.0.body_snapshot', 'Keep my words but hide my public identity.')
            ->assertJsonPath('history.0.attachment_asset_ids_snapshot.0', $siteAssetId);
        $this->assertDatabaseHas('content_comments', [
            'id' => $commentId,
            'author_user_id' => $member->id,
            'author_name_snapshot' => 'Original Comment Author',
            'author_username_snapshot' => 'originalcommentauthor',
        ]);
    }

    public function test_personal_gallery_assets_cannot_be_attached_to_site_comments(): void
    {
        [$owner, $tenantId, $pageId] = $this->createPublishedPage('comments-personal-gallery@example.test');
        $personalAssetId = 990001;
        DB::table('user_media_assets')->insert([
            'id' => $personalAssetId,
            'owner_user_id' => $owner->id,
            'original_name' => 'private-personal-photo.jpg',
            'mime_type' => 'image/jpeg',
            'byte_size' => 1024,
            'checksum_sha256' => str_repeat('c', 64),
            'source_checksum_sha256' => str_repeat('c', 64),
            'source_byte_size' => 1024,
            'storage_disk' => 'media_private',
            'original_path' => 'private/personal-photo.jpg',
            'processing_status' => 'ready',
            'metadata' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'This must not expose a personal gallery file.',
            'attachment_asset_ids' => [$personalAssetId],
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('content_comments', [
            'body' => 'This must not expose a personal gallery file.',
        ]);
        $this->assertDatabaseMissing('site_media_usages', [
            'asset_id' => $personalAssetId,
            'content_type' => 'content_comment',
        ]);
    }

    public function test_comment_endpoints_enforce_permissions_within_the_installation(): void
    {
        [$owner, $tenantId, $pageId] = $this->createPublishedPage('comments-security@example.test');
        $member = User::factory()->create(['status' => 'active']);
        $this->actingAs($member)->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'No permission comment',
        ])->assertForbidden();

        $this->actingAs($owner)->getJson('/api/v1/content/pages/'.$pageId.'/comments')->assertOk();
    }
    public function test_deleting_comments_removes_live_media_usages_but_preserves_history_snapshots(): void
    {
        Storage::fake('media_private');
        [$owner, , $pageId] = $this->createPublishedPage('comments-media-cleanup@example.test');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('comment-attachment.txt', 'comment attachment'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $parent = $this->actingAs($owner)->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'Parent with media',
            'attachment_asset_ids' => [$assetId],
        ])->assertCreated();
        $parentId = (int) $parent->json('comment.id');
        $this->postJson('/api/v1/content/comments/'.$parentId.'/review', ['decision' => 'approve'])->assertOk();

        $reply = $this->postJson('/api/v1/content/pages/'.$pageId.'/comments', [
            'body' => 'Reply with media',
            'parent_comment_id' => $parentId,
            'attachment_asset_ids' => [$assetId],
        ])->assertCreated();
        $replyId = (int) $reply->json('comment.id');

        self::assertSame(2, DB::table('site_media_usages')
            ->where('content_type', 'content_comment')
            ->where('asset_id', $assetId)
            ->count());

        $this->deleteJson('/api/v1/content/comments/'.$parentId)->assertOk();

        self::assertSame(0, DB::table('site_media_usages')
            ->where('content_type', 'content_comment')
            ->where('asset_id', $assetId)
            ->count());

        foreach ([$parentId, $replyId] as $commentId) {
            $history = DB::table('content_comment_moderation_history')
                ->where('comment_reference_id', $commentId)
                ->where('to_status', 'deleted')
                ->first();

            self::assertNotNull($history);
            self::assertSame(
                [$assetId],
                json_decode((string) $history->attachment_asset_ids_snapshot, true, 512, JSON_THROW_ON_ERROR),
            );
        }
    }

}
