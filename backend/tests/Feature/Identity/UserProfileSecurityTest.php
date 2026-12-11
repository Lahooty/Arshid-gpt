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

final class UserProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_update_ignores_client_supplied_authority_and_account_fields(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Profile Security Owner',
            'profile-security-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')
            ->where('owner_user_id', $owner->id)
            ->value('tenant_id');

        $member = User::factory()->create([
            'name' => 'Before Name',
            'group_code' => '1280',
        ]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->patchJson('/api/v1/user', [
                'name' => 'After Name',
                'group_code' => '1010',
                'tenant_id' => 'f4e5c7a2-31d9-4a7b-9f42-82f7a2a1c0de',
                'owner_user_id' => $member->id,
                'is_owner' => true,
                'grants_all_permissions' => true,
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'After Name')
            ->assertJsonPath('user.group_code', '1280');

        $this->assertDatabaseHas('identity_memberships', [
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseMissing('accounts', [
            'tenant_id' => 'f4e5c7a2-31d9-4a7b-9f42-82f7a2a1c0de',
            'owner_user_id' => $member->id,
        ]);
        self::assertSame($owner->id, DB::table('accounts')->where('tenant_id', $tenantId)->value('owner_user_id'));
    }

    public function test_profile_avatar_must_be_a_ready_image_owned_by_the_same_user_in_user_media_library(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Avatar Owner', 'avatar-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('avatar.png', 96, 96)->mimeType('image/png'),
            'avatar' => true,
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->patchJson('/api/v1/user', ['name' => 'Avatar Owner', 'avatar_asset_id' => $assetId])
            ->assertOk()
            ->assertJsonPath('avatar.id', $assetId)
            ->assertJsonPath('avatar.mime_type', 'image/webp');

        $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('avatar.id', $assetId);
        self::assertSame($assetId, (int) DB::table('users')->where('id', $owner->id)->value('avatar_asset_id'));
        $avatarEvent = DB::table('identity_activity_logs')
            ->where('tenant_id', $tenantId)
            ->where('target_user_id', $owner->id)
            ->where('event_key', 'identity.profile.updated')
            ->orderByDesc('id')
            ->first();
        self::assertNotNull($avatarEvent);
        $avatarMetadata = json_decode((string) $avatarEvent->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['avatar'], $avatarMetadata['changed_fields']);
        self::assertNull($avatarMetadata['avatar_asset_id_before']);
        self::assertSame($assetId, $avatarMetadata['avatar_asset_id_after']);
        $this->deleteJson('/api/v1/media/user/assets/'.$assetId)
            ->assertStatus(409)->assertJsonPath('error.code', 'AVATAR_IN_USE');
        $this->postJson('/api/v1/media/user/assets/bulk-delete', ['asset_ids' => [$assetId]])
            ->assertStatus(207)
            ->assertJsonPath('results.0.code', 'AVATAR_IN_USE');
        self::assertNull(DB::table('user_media_assets')->where('id', $assetId)->value('deleted_at'));

        $other = User::factory()->create(['name' => 'Other Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId, 'user_id' => $other->id, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($other)->patchJson('/api/v1/user', ['name' => 'Other Member', 'avatar_asset_id' => $assetId])
            ->assertUnprocessable();

        $this->actingAs($owner)->patchJson('/api/v1/user', ['name' => 'Avatar Owner', 'avatar_asset_id' => null])
            ->assertOk()->assertJsonPath('avatar', null);
        self::assertNull(DB::table('users')->where('id', $owner->id)->value('avatar_asset_id'));
        $clearEvent = DB::table('identity_activity_logs')
            ->where('tenant_id', $tenantId)
            ->where('target_user_id', $owner->id)
            ->where('event_key', 'identity.profile.updated')
            ->orderByDesc('id')
            ->first();
        self::assertNotNull($clearEvent);
        $clearMetadata = json_decode((string) $clearEvent->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['avatar'], $clearMetadata['changed_fields']);
        self::assertSame($assetId, $clearMetadata['avatar_asset_id_before']);
        self::assertNull($clearMetadata['avatar_asset_id_after']);
        $this->deleteJson('/api/v1/media/user/assets/'.$assetId)->assertOk();
    }
}
