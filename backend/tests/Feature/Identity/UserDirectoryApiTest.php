<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class UserDirectoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_list_only_members_of_the_current_account_with_safe_fields(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Directory Owner',
            'directory-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $member = User::factory()->create([
            'name' => 'Directory Member',
            'email' => 'directory-member@example.test',
            'username' => 'directory-member',
            'group_code' => '1300',
        ]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(BootstrapOwner::class)->execute(
            'Other Account Owner',
            'directory-other-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $uploadPermissionId = DB::table('identity_permissions')->where('key', 'user_media.assets.create')->value('id');
        self::assertNotNull($uploadPermissionId);
        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'permission_id' => $uploadPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $avatarUpload = $this->actingAs($member)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('directory-avatar.png', 96, 96)->mimeType('image/png'),
            'avatar' => true,
        ])->assertCreated();
        $avatarId = (int) $avatarUpload->json('asset.id');
        $this->patchJson('/api/v1/user', ['name' => 'Directory Member', 'avatar_asset_id' => $avatarId])->assertOk();
        $this->getJson('/api/v1/media/user/assets')->assertForbidden();
        $profile = $this->getJson('/api/v1/user')->assertOk();
        self::assertSame(route('user.avatar.show'), $profile->json('avatar.url'));
        $this->get((string) $profile->json('avatar.url'))->assertOk()->assertHeader('Content-Type', 'image/webp');
        DB::table('identity_memberships')->where('tenant_id', $tenantId)->where('user_id', $member->id)->update(['status' => 'inactive', 'updated_at' => now()]);

        $roleId = DB::table('identity_roles')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Content Editor',
            'code' => 'directory-content-editor',
            'role_class' => 'custom',
            'level' => 0,
            'is_system' => false,
            'grants_all_permissions' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupId = DB::table('identity_groups')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Editorial Team',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_group_roles')->insert([
            'group_id' => $groupId,
            'role_id' => $roleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $membershipId = (int) DB::table('identity_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $member->id)
            ->value('id');
        DB::table('identity_user_groups')->insert([
            'membership_id' => $membershipId,
            'group_id' => $groupId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)->getJson('/api/v1/identity/users?per_page=10')->assertOk();

        $response->assertJsonPath('per_page', 10);
        $response->assertJsonFragment([
            'id' => $member->id,
            'name' => 'Directory Member',
            'email' => 'directory-member@example.test',
            'username' => 'directory-member',
            'group_code' => '1300',
            'membership_status' => 'inactive',
            'avatar' => [
                'id' => $avatarId,
                'mime_type' => 'image/webp',
                'width' => 96,
                'height' => 96,
                'url' => route('identity.users.avatar', ['userId' => $member->id]),
            ],
        ]);
        $response->assertJsonPath('data.0.role_id', $roleId);
        $response->assertJsonPath('data.0.role_name', 'Content Editor');
        $response->assertJsonPath('data.0.roles.0.name', 'Content Editor');
        $response->assertJsonPath('data.0.groups.0.name', 'Editorial Team');
        $response->assertJsonPath('data.1.roles.0.name', 'System Owner');
        $response->assertJsonMissing(['email' => 'directory-other-owner@example.test']);
        $response->assertJsonMissingPath('data.0.password');
        $response->assertJsonMissingPath('data.0.avatar_asset_id');
        $response->assertJsonMissingPath('data.1.avatar.name');
        $this->actingAs($owner)->get('/api/v1/identity/users/'.$member->id.'/avatar')->assertOk()->assertHeader('Content-Type', 'image/webp');
        self::assertStringNotContainsString('"sid"', $response->getContent());
    }

    public function test_member_without_member_view_permission_cannot_list_users(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Directory Security Owner',
            'directory-security-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $member = User::factory()->create(['name' => 'No Directory Permission']);

        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)->getJson('/api/v1/identity/users')->assertForbidden();
    }

    public function test_member_directory_requires_authentication_and_bounds_page_size(): void
    {
        $this->getJson('/api/v1/identity/users')->assertUnauthorized();

        $owner = app(BootstrapOwner::class)->execute(
            'Directory Pagination Owner',
            'directory-pagination-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $this->actingAs($owner)->getJson('/api/v1/identity/users?per_page=101')->assertUnprocessable();
    }
}
