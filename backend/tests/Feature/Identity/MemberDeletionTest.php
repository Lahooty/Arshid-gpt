<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class MemberDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_deletes_member_without_erasing_identity_or_authorship_and_transfers_current_content_ownership(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Deletion Owner',
            'deletion-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create([
            'name' => 'Historical Author',
            'email' => 'historical-author@example.test',
            'username' => 'historicalauthor',
            'password' => Hash::make('MemberPass9!'),
            'status' => 'active',
            'remember_token' => 'remember-me-token',
        ]);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pageIds = [];
        foreach ([['owned-page', $member->id], ['legacy-page', null]] as [$slug, $currentOwnerId]) {
            $pageIds[] = DB::table('content_pages')->insertGetId([
                'tenant_id' => $tenantId,
                'title' => $slug,
                'slug' => $slug,
                'blocks' => json_encode([['type' => 'text', 'data' => ['text' => 'Preserved content']]], JSON_THROW_ON_ERROR),
                'status' => 'published',
                'author_user_id' => $member->id,
                'current_owner_user_id' => $currentOwnerId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        foreach ($pageIds as $pageId) {
            DB::table('content_page_author_history')->insert([
                'tenant_id' => $tenantId,
                'content_page_id' => $pageId,
                'author_user_id' => $member->id,
                'assigned_by_user_id' => $member->id,
                'assigned_at' => now(),
            ]);
        }

        DB::table('content_comments')->insert([
            'tenant_id' => $tenantId,
            'content_page_id' => $pageIds[0],
            'content_page_reference_id' => $pageIds[0],
            'page_title_snapshot' => 'owned-page',
            'page_slug_snapshot' => 'owned-page',
            'parent_comment_id' => null,
            'author_user_id' => $member->id,
            'author_name_snapshot' => 'Historical Author',
            'author_username_snapshot' => 'historicalauthor',
            'body' => 'A preserved historical comment.',
            'status' => 'published',
            'review_note' => null,
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => null,
        ]);

        DB::table('content_comments')->insert([
            'tenant_id' => $tenantId,
            'content_page_id' => $pageIds[0],
            'content_page_reference_id' => $pageIds[0],
            'page_title_snapshot' => 'owned-page',
            'page_slug_snapshot' => 'owned-page',
            'parent_comment_id' => null,
            'author_user_id' => $member->id,
            'author_name_snapshot' => 'Historical Author',
            'author_username_snapshot' => 'historicalauthor',
            'body' => 'A soft-deleted comment that must not be counted.',
            'status' => 'published',
            'review_note' => null,
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => now(),
        ]);

        $personalAssetId = DB::table('user_media_assets')->insertGetId([
            'tenant_id' => $tenantId,
            'owner_user_id' => $member->id,
            'original_name' => 'personal-gallery-image.jpg',
            'mime_type' => 'image/jpeg',
            'byte_size' => 1024,
            'checksum_sha256' => str_repeat('a', 64),
            'original_path' => 'personal/'.$member->id.'/personal-gallery-image.jpg',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sessions')->insert([
            'id' => 'member-active-session',
            'user_id' => $member->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Member test session',
            'payload' => 'test-session-payload',
            'last_activity' => now()->timestamp,
        ]);

        $preview = $this->actingAs($owner)->postJson('/api/v1/identity/users/'.$member->id.'/deletion-preview')
            ->assertOk()
            ->assertJsonPath('challenge.impacts.content_pages_to_transfer', 2)
            ->assertJsonPath('challenge.impacts.comments_to_anonymize', 1)
            ->json('challenge');

        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $preview['token'],
            'challenge_phrase' => $preview['phrase'],
            'confirm_impacts' => true,
            'reason' => 'End of collaboration',
        ])->assertOk()
            ->assertJsonPath('member.user_id', (int) $member->id)
            ->assertJsonPath('member.status', 'active')
            ->assertJsonPath('member.membership_status', 'revoked')
            ->assertJsonPath('member.transferred_content_count', 2)
            ->assertJsonPath('member.anonymized_comment_count', 1);

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'name' => 'Historical Author',
            'email' => 'historical-author@example.test',
            'status' => 'active',
            'deleted_at' => null,
            'remember_token' => 'remember-me-token',
        ]);
        $this->assertDatabaseHas('identity_memberships', [
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'revoked',
        ]);
        $this->assertDatabaseMissing('sessions', ['id' => 'member-active-session']);
        $this->assertDatabaseHas('user_media_assets', [
            'id' => $personalAssetId,
            'owner_user_id' => $member->id,
            'original_name' => 'personal-gallery-image.jpg',
            'deleted_at' => null,
        ]);

        foreach ($pageIds as $pageId) {
            $this->assertDatabaseHas('content_pages', [
                'id' => $pageId,
                'author_user_id' => $member->id,
                'current_owner_user_id' => $owner->id,
                'status' => 'published',
            ]);
            $this->assertDatabaseHas('content_page_author_history', [
                'tenant_id' => $tenantId,
                'content_page_id' => $pageId,
                'author_user_id' => $member->id,
            ]);
            $this->assertDatabaseHas('content_page_ownership_history', [
                'tenant_id' => $tenantId,
                'content_page_id' => $pageId,
                'previous_owner_user_id' => $member->id,
                'new_owner_user_id' => $owner->id,
                'transferred_by_user_id' => $owner->id,
                'reason' => 'member_deleted',
            ]);
        }

        $this->assertDatabaseHas('content_comments', [
            'tenant_id' => $tenantId,
            'author_user_id' => $member->id,
            'body' => 'A preserved historical comment.',
            'deleted_at' => null,
        ]);
        $commentView = app(\\Modules\\Content\\Application\\Comment\\GetContentComments::class)->forPage($tenantId, $pageIds[0]);
        $this->assertSame('Anonymous User', $commentView['items'][0]['author_display_name']);
        $this->assertFalse($commentView['items'][0]['author_identity_deleted']);
        $this->assertTrue($commentView['items'][0]['author_membership_revoked']);

        $this->assertDatabaseHas('identity_activity_logs', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $owner->id,
            'target_user_id' => $member->id,
            'event_key' => 'identity.member.removed_from_site',
        ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/content/pages/'.$pageIds[0].'/ownership-history')
            ->assertOk()
            ->assertJsonPath('history.0.previous_owner_name', 'Historical Author')
            ->assertJsonPath('history.0.new_owner_name', 'Deletion Owner')
            ->assertJsonPath('history.0.reason', 'member_deleted');

        $this->actingAs($owner)
            ->getJson('/api/v1/identity/users?status=revoked')
            ->assertOk()
            ->assertJsonFragment([
                'username' => 'historicalauthor',
                'identity_status' => 'active',
                'membership_status' => 'revoked',
                'name' => 'Historical Author',
            ]);

        $this->actingAs($owner)
            ->getJson('/api/v1/identity/users/by-username/historicalauthor')
            ->assertOk()
            ->assertJsonPath('user.identity_status', 'active')
            ->assertJsonPath('user.membership_status', 'revoked')
            ->assertJsonPath('user.deleted_by_user_id', (int) $owner->id)
            ->assertJsonPath('user.activity.0.event_key', 'identity.member.removed_from_site');

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'active', 'deleted_at' => null]);
        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id, [
            'name' => 'Should Not Update Former Member',
        ])->assertStatus(409);
        $this->actingAs($owner)->getJson('/api/v1/identity/users/'.$member->id.'/avatar-options')->assertNotFound();
        auth()->logout();
        $this->postJson('/api/v1/auth/login', [
            'email' => 'historical-author@example.test',
            'password' => 'MemberPass9!',
        ])->assertUnprocessable();
    }

    public function test_account_owner_cannot_be_deleted_through_member_management(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Protected Owner',
            'protected-delete-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );

        $this->actingAs($owner)
            ->postJson('/api/v1/identity/users/'.$owner->id.'/deletion-preview')
            ->assertForbidden();

        $this->assertDatabaseHas('users', [
            'id' => $owner->id,
            'status' => 'active',
            'deleted_at' => null,
        ]);
    }

    public function test_account_owner_can_delete_active_super_admin_and_authority_is_revoked(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Super Admin Deletion Owner',
            'super-admin-deletion-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create(['name' => 'Protected Super Admin', 'username' => 'protectedsuperadmin', 'status' => 'active']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('identity_super_admins')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'previous_group_code' => '1000',
            'assigned_by_user_id' => $owner->id, 'revoked_by_user_id' => null, 'status' => 'active',
            'assigned_at' => now(), 'revoked_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $preview = $this->actingAs($owner)->postJson('/api/v1/identity/users/'.$member->id.'/deletion-preview')->assertOk()->json('challenge');
        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $preview['token'],
            'challenge_phrase' => $preview['phrase'],
            'confirm_impacts' => true,
        ])->assertOk()->assertJsonPath('member.status', 'active');

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'active', 'deleted_at' => null]);
        $this->assertDatabaseHas('identity_memberships', ['tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'revoked']);
        $this->assertDatabaseHas('identity_super_admins', [
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'revoked', 'revoked_by_user_id' => $owner->id,
        ]);
    }

    public function test_deletion_requires_server_phrase_and_explicit_second_confirmation(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Deletion Challenge Owner',
            'deletion-challenge-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create(['username' => 'titan', 'status' => 'active']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $preview = $this->actingAs($owner)->postJson('/api/v1/identity/users/'.$member->id.'/deletion-preview')
            ->assertOk()->json('challenge');

        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $preview['token'],
            'challenge_phrase' => 'WRONGPHRASE',
            'confirm_impacts' => true,
        ])->assertUnprocessable();

        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $preview['token'],
            'challenge_phrase' => $preview['phrase'],
            'confirm_impacts' => false,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'active']);
    }

    public function test_deletion_preview_is_invalidated_when_member_content_changes_before_final_confirmation(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Preview Race Owner',
            'preview-race-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create(['name' => 'Preview Race Member', 'username' => 'previewracemember', 'status' => 'active']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $preview = $this->actingAs($owner)->postJson('/api/v1/identity/users/'.$member->id.'/deletion-preview')
            ->assertOk()->assertJsonPath('challenge.impacts.content_pages_to_transfer', 0)->json('challenge');

        $pageId = DB::table('content_pages')->insertGetId([
            'tenant_id' => $tenantId,
            'title' => 'Created after preview',
            'slug' => 'created-after-preview',
            'blocks' => json_encode([['type' => 'text', 'data' => ['text' => 'New content']]], JSON_THROW_ON_ERROR),
            'status' => 'published',
            'author_user_id' => $member->id,
            'current_owner_user_id' => $member->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $preview['token'],
            'challenge_phrase' => $preview['phrase'],
            'confirm_impacts' => true,
        ])->assertStatus(409);

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'active', 'deleted_at' => null]);
        $this->assertDatabaseHas('content_pages', ['id' => $pageId, 'current_owner_user_id' => $member->id]);
    }


    public function test_membership_removal_challenge_expires_after_ten_minutes(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Expired Challenge Owner',
            'expired-challenge-owner@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $member = User::factory()->create(['username' => 'expiredmember', 'status' => 'active']);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $challenge = $this->actingAs($owner)
            ->postJson('/api/v1/identity/users/'.$member->id.'/deletion-preview')
            ->assertOk()
            ->json('challenge');

        $this->travel(11)->minutes();

        $this->actingAs($owner)->deleteJson('/api/v1/identity/users/'.$member->id, [
            'challenge_token' => $challenge['token'],
            'challenge_phrase' => $challenge['phrase'],
            'confirm_impacts' => true,
        ])->assertUnprocessable();

        $this->assertDatabaseHas('users', ['id' => $member->id, 'status' => 'active', 'deleted_at' => null]);
        $this->assertDatabaseHas('identity_memberships', ['tenant_id' => $tenantId, 'user_id' => $member->id, 'status' => 'active']);
    }

    public function test_member_from_another_account_cannot_be_deleted(): void
    {
        $ownerA = app(BootstrapOwner::class)->execute(
            'Deletion Tenant A',
            'deletion-tenant-a@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $ownerB = app(BootstrapOwner::class)->execute(
            'Deletion Tenant B',
            'deletion-tenant-b@example.test',
            'OwnerPass9!',
            SiteCountryCode::AZ,
        );
        $memberB = User::factory()->create(['name' => 'Foreign Tenant Member', 'username' => 'foreigntenantmember']);
        $tenantB = (string) DB::table('accounts')->where('owner_user_id', $ownerB->id)->value('tenant_id');
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantB,
            'user_id' => $memberB->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($ownerA)
            ->postJson('/api/v1/identity/users/'.$memberB->id.'/deletion-preview')
            ->assertNotFound();

        $this->assertDatabaseHas('users', ['id' => $memberB->id, 'status' => 'active']);
    }
}
