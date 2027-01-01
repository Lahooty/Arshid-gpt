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

    public function test_owner_can_list_installation_users_with_safe_fields(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Directory Owner',
            'directory-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $member = User::factory()->create([
            'name' => 'Directory Member',
            'email' => 'directory-member@example.test',
            'username' => 'directory-member',
            'group_code' => '1300',
        ]);
        $other = User::factory()->create(['name' => 'Other Installation User', 'email' => 'directory-other-user@example.test']);

        $uploadPermissionId = DB::table('identity_permissions')->where('key', 'user_media.assets.create')->value('id');
        self::assertNotNull($uploadPermissionId);
        DB::table('identity_user_permission_overrides')->insert([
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
        DB::table('users')->where('id', $member->id)->update(['status' => 'suspended', 'updated_at' => now()]);

        $roleId = DB::table('identity_roles')->insertGetId([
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
        DB::table('identity_user_groups')->insert([
            'user_id' => $member->id,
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
            'status' => 'suspended',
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
        $response->assertJsonFragment(['email' => 'directory-other-user@example.test']);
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
        $member = User::factory()->create(['name' => 'No Directory Permission']);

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
