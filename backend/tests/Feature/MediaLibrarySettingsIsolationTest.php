<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use RuntimeException;
use Tests\TestCase;

final class MediaLibrarySettingsIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_and_user_library_settings_are_persisted_independently(): void
    {
        [$owner, $tenantId] = $this->owner('media-settings-independent@example.com');

        $siteSettings = [
            'max_file_bytes' => 20971520,
            'max_avatar_bytes' => 1048576,
            'max_image_width' => 5000,
            'max_image_height' => 4000,
            'webp_quality' => 70,
            'storage_quota_bytes' => 2097152,
            'max_image_bytes' => 3145728,
            'max_video_bytes' => 41943040,
            'max_audio_bytes' => 15728640,
            'max_document_bytes' => 18874368,
            'max_font_bytes' => 4194304,
            'min_image_ppi' => 80,
            'max_image_ppi' => 300,
            'max_gif_frames' => 80,
            'trash_retention_days' => 15,
            'use_date_path' => false,
            'allowed_mimes' => ['image/jpeg', 'image/png'],
        ];
        $userSettings = [
            'max_file_bytes' => 31457280,
            'max_avatar_bytes' => 3145728,
            'max_image_width' => 3000,
            'max_image_height' => 2500,
            'webp_quality' => 91,
            'storage_quota_bytes' => 4194304,
            'max_image_bytes' => 4194304,
            'max_video_bytes' => 47185920,
            'max_audio_bytes' => 17825792,
            'max_document_bytes' => 19922944,
            'max_font_bytes' => 4718592,
            'min_image_ppi' => 100,
            'max_image_ppi' => 450,
            'max_gif_frames' => 120,
            'trash_retention_days' => 45,
            'use_date_path' => true,
            'allowed_mimes' => ['image/webp', 'application/pdf'],
        ];

        $this->actingAs($owner)
            ->patchJson('/api/v1/media/site/settings', $siteSettings)
            ->assertOk()
            ->assertJsonPath('settings', $siteSettings);

        $this->patchJson('/api/v1/media/user/settings', $userSettings)
            ->assertOk()
            ->assertJsonPath('settings', $userSettings);

        $this->getJson('/api/v1/media/site/settings')
            ->assertOk()
            ->assertJsonPath('settings', $siteSettings);

        $this->getJson('/api/v1/media/user/settings')
            ->assertOk()
            ->assertJsonPath('settings', $userSettings);

        self::assertDatabaseHas('site_media_library_settings', [
            'tenant_id' => $tenantId,
            'webp_quality' => 70,
            'max_file_bytes' => 20971520,
            'storage_quota_bytes' => 2097152,
        ]);
        self::assertDatabaseHas('user_media_library_settings', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'webp_quality' => 91,
            'max_file_bytes' => 31457280,
            'storage_quota_bytes' => 4194304,
        ]);
    }

    public function test_user_library_settings_are_isolated_per_owner_inside_the_same_tenant(): void
    {
        [$owner, $tenantId] = $this->owner('media-settings-owner@example.com');
        $member = User::factory()->create(['name' => 'Media Settings Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $viewPermissionId = DB::table('identity_permissions')->where('key', 'user_media.assets.view')->value('id');
        self::assertNotNull($viewPermissionId);
        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'permission_id' => (int) $viewPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->patchJson('/api/v1/media/user/settings', ['webp_quality' => 93])
            ->assertOk()
            ->assertJsonPath('settings.webp_quality', 93);

        $this->actingAs($member)
            ->getJson('/api/v1/media/user/settings')
            ->assertOk()
            ->assertJsonPath('settings.webp_quality', 82);

        self::assertDatabaseHas('user_media_library_settings', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'webp_quality' => 93,
        ]);
        self::assertDatabaseHas('user_media_library_settings', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $member->id,
            'webp_quality' => 82,
        ]);
    }

    public function test_storage_quotas_ignore_assets_from_the_other_library(): void
    {
        [$owner, $tenantId] = $this->owner('media-settings-quota-user-to-site@example.com');

        $userUpload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('quota-user.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
        DB::table('user_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('owner_user_id', $owner->id)
            ->where('id', (int) $userUpload->json('asset.id'))
            ->update(['byte_size' => 1048576]);

        $this->patchJson('/api/v1/media/site/settings', ['storage_quota_bytes' => 1048576])->assertOk();
        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('quota-site.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();

        [$secondOwner] = $this->owner('media-settings-quota-site-to-user@example.com');
        $secondAccount = app(CurrentAccount::class)->forUser((int) $secondOwner->getAuthIdentifier());
        self::assertNotNull($secondAccount);
        $secondTenantId = (string) $secondAccount->tenant_id;

        $siteUpload = $this->actingAs($secondOwner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('quota-site-source.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
        DB::table('site_media_assets')
            ->where('tenant_id', $secondTenantId)
            ->where('id', (int) $siteUpload->json('asset.id'))
            ->update(['byte_size' => 1048576]);

        $this->patchJson('/api/v1/media/user/settings', ['storage_quota_bytes' => 1048576])->assertOk();
        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('quota-user-target.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
    }

    public function test_media_replacement_cannot_exceed_its_own_library_quota(): void
    {
        [$owner, $tenantId] = $this->owner('media-settings-replacement-quota@example.com');

        $first = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('quota-replace-first.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
        $second = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('quota-replace-second.png', 80, 80)->mimeType('image/png'),
        ])->assertCreated();

        DB::table('site_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $second->json('asset.id'))
            ->update(['byte_size' => 1048576]);

        $this->patchJson('/api/v1/media/site/settings', ['storage_quota_bytes' => 1048576])->assertOk();

        $this->postJson('/api/v1/media/site/assets/'.(int) $first->json('asset.id').'/versions', [
            'file' => UploadedFile::fake()->image('quota-replace-new.png', 96, 96)->mimeType('image/png'),
        ])->assertStatus(413)
            ->assertJsonPath('error.code', 'STORAGE_QUOTA_EXCEEDED');
    }

    public function test_explicitly_empty_mime_allow_list_blocks_upload_in_both_libraries(): void
    {
        [$owner] = $this->owner('media-settings-empty-mimes@example.com');

        foreach (['site', 'user'] as $library) {
            $this->actingAs($owner)
                ->patchJson('/api/v1/media/'.$library.'/settings', ['allowed_mimes' => []])
                ->assertOk()
                ->assertJsonPath('settings.allowed_mimes', []);

            $this->postJson('/api/v1/media/'.$library.'/assets', [
                'file' => UploadedFile::fake()->image('blocked-'.$library.'.png', 64, 64)->mimeType('image/png'),
            ])->assertStatus(415)->assertJsonPath('error.code', 'FILE_TYPE_NOT_ALLOWED');
        }
    }

    public function test_crop_dimension_limit_uses_the_selected_library_settings(): void
    {
        [$owner] = $this->owner('media-settings-crop-limit@example.com');

        foreach (['site', 'user'] as $library) {
            $upload = $this->actingAs($owner)->postJson('/api/v1/media/'.$library.'/assets', [
                'file' => UploadedFile::fake()->image('crop-limit-'.$library.'.png', 80, 80)->mimeType('image/png'),
            ])->assertCreated();

            $this->patchJson('/api/v1/media/'.$library.'/settings', [
                'max_image_width' => 64,
                'max_image_height' => 64,
            ])->assertOk();

            $this->postJson('/api/v1/media/'.$library.'/assets/'.(int) $upload->json('asset.id').'/crop', [
                'x' => 0,
                'y' => 0,
                'width' => 80,
                'height' => 80,
                'operation' => 'save',
            ])->assertUnprocessable();
        }
    }

    public function test_rollback_refuses_to_drop_owner_specific_settings(): void
    {
        [$owner, $tenantId] = $this->owner('media-settings-rollback@example.com');

        $this->actingAs($owner)
            ->patchJson('/api/v1/media/site/settings', ['webp_quality' => 70])
            ->assertOk();
        $this->patchJson('/api/v1/media/user/settings', ['webp_quality' => 91])
            ->assertOk();

        $migration = require database_path('migrations/2026_11_04_000000_split_media_library_settings.php');

        try {
            $migration->down();
            self::fail('Rollback must reject owner-specific settings that the legacy schema cannot preserve.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('rollback is unsafe', $exception->getMessage());
        }

        self::assertTrue(Schema::hasTable('site_media_library_settings'));
        self::assertTrue(Schema::hasTable('user_media_library_settings'));
        self::assertFalse(Schema::hasTable('media_library_settings'));
        self::assertDatabaseHas('user_media_library_settings', [
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'webp_quality' => 91,
        ]);
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Settings Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
