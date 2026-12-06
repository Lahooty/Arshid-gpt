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
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class MediaImageOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_image_editor_png_output_can_replace_any_supported_image_source(): void
    {
        [$owner] = $this->owner('media-editor-png-output@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('editor-source.jpg', 80, 60)->mimeType('image/jpeg'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->actingAs($owner)->post('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('editor-output.png', 80, 60)->mimeType('image/png'),
            'editor_output' => '1',
            'editor_crop_applied' => '0',
            'editor_crop_ratio' => 'original',
            'editor_crop_width' => '80',
            'editor_crop_height' => '60',
        ])->assertOk();

        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        self::assertSame('image/webp', $asset->mime_type);
        self::assertSame(
            'image/png',
            json_decode((string) $asset->metadata, true, 512, JSON_THROW_ON_ERROR)['source_mime_type'],
        );
    }

    public function test_image_editor_refuses_to_flatten_animated_assets_for_version_and_copy(): void
    {
        [$owner] = $this->owner('media-editor-animation-guard@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('animated-source.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        $metadata = json_decode((string) $asset->metadata, true, 512, JSON_THROW_ON_ERROR);
        $metadata['is_animated'] = true;
        DB::table('site_media_assets')->where('id', $assetId)->update([
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ]);

        $editorFields = [
            'editor_output' => '1',
            'editor_crop_applied' => '0',
            'editor_crop_ratio' => 'original',
            'editor_crop_width' => '80',
            'editor_crop_height' => '60',
        ];

        $this->actingAs($owner)->post('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('animated-edited.png', 80, 60)->mimeType('image/png'),
            ...$editorFields,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'ANIMATED_IMAGE_EDITOR_UNSUPPORTED');

        $this->actingAs($owner)->post('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('animated-copy.png', 80, 60)->mimeType('image/png'),
            'editor_source_asset_id' => (string) $assetId,
            ...$editorFields,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'ANIMATED_IMAGE_EDITOR_UNSUPPORTED');
    }

    public function test_editor_save_paths_enforce_the_library_crop_ratio_policy(): void
    {
        [$owner] = $this->owner('media-editor-crop-policy@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('editor-source.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $originalPath = DB::table('site_media_assets')->where('id', $assetId)->value('original_path');

        $settings = $this->actingAs($owner)->getJson('/api/v1/settings/media')->assertOk();
        $configuration = $settings->json('data');
        $configuration['media_types']['images']['crop']['enabled'] = true;
        $configuration['media_types']['images']['crop']['mode'] = 'fixed';
        $configuration['media_types']['images']['crop']['aspect_ratio'] = '3:4';

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => $settings->json('revision'),
            'configuration' => $configuration,
        ])->assertOk();

        $this->actingAs($owner)->post('/api/v1/media/site/assets/'.$assetId.'/versions', [
            'file' => UploadedFile::fake()->image('editor-version.png', 40, 30)->mimeType('image/png'),
            'editor_output' => '1',
            'editor_crop_applied' => '1',
            'editor_crop_ratio' => '4:3',
            'editor_crop_width' => '40',
            'editor_crop_height' => '30',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'MEDIA_CROP_POLICY_VIOLATION');

        $this->actingAs($owner)->post('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('editor-copy.png', 40, 30)->mimeType('image/png'),
            'editor_output' => '1',
            'editor_source_asset_id' => (string) $assetId,
            'editor_crop_applied' => '1',
            'editor_crop_ratio' => '4:3',
            'editor_crop_width' => '40',
            'editor_crop_height' => '30',
        ])->assertUnprocessable()->assertJsonPath('error.code', 'MEDIA_CROP_POLICY_VIOLATION');

        self::assertSame($originalPath, DB::table('site_media_assets')->where('id', $assetId)->value('original_path'));
    }

    public function test_crop_save_replaces_asset_and_preserves_previous_version(): void
    {
        [$owner, $tenantId] = $this->owner('media-crop-save@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('crop-source.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/crop', [
            'x' => 5, 'y' => 5, 'width' => 40, 'height' => 30, 'operation' => 'save',
        ])->assertOk()->assertJsonPath('width', 40)->assertJsonPath('height', 30);

        $after = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertSame(40, (int) $after->width);
        self::assertSame(30, (int) $after->height);
        self::assertNotSame($before->original_path, $after->original_path);
        self::assertDatabaseHas('site_media_asset_versions', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'original_path' => $before->original_path,
            'checksum_sha256' => $before->checksum_sha256,
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.crop.saved',
        ]);
    }

    public function test_crop_save_and_copy_creates_independent_asset_without_replacing_source(): void
    {
        [$owner, $tenantId] = $this->owner('media-crop-copy@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('crop-copy.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();

        $response = $this->postJson('/api/v1/media/site/assets/'.$assetId.'/crop', [
            'x' => 0, 'y' => 0, 'width' => 32, 'height' => 24, 'operation' => 'save_and_copy',
        ])->assertOk();
        $newId = (int) $response->json('asset_id');

        self::assertNotSame($assetId, $newId);
        self::assertDatabaseHas('site_media_assets', ['id' => $assetId, 'original_path' => $before->original_path]);
        self::assertDatabaseHas('site_media_assets', ['id' => $newId, 'tenant_id' => $tenantId, 'width' => 32, 'height' => 24]);
        self::assertDatabaseHas('site_media_asset_versions', ['asset_id' => $newId, 'version_number' => 1]);
    }

    public function test_crop_is_blocked_when_site_asset_has_more_than_one_active_usage(): void
    {
        [$owner, $tenantId] = $this->owner('media-crop-multi-usage@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('multi-usage.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        foreach (['hero', 'footer'] as $index => $key) {
            DB::table('site_media_usages')->insert([
                'tenant_id' => $tenantId,
                'asset_id' => $assetId,
                'content_type' => 'content_page',
                'content_id' => (string) (100 + $index),
                'usage_key' => $key,
                'alt_override' => null,
                'alt_override_set' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/crop', [
            'x' => 0, 'y' => 0, 'width' => 30, 'height' => 30, 'operation' => 'save_and_copy',
        ])->assertUnprocessable();

        self::assertDatabaseCount('site_media_usages', 2);
        self::assertSame(80, (int) DB::table('site_media_assets')->where('id', $assetId)->value('width'));
    }

    public function test_text_watermark_generates_webp_version_and_audit_event(): void
    {
        [$owner, $tenantId] = $this->owner('media-watermark-text@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('watermark.png', 100, 80)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();

        $presetId = DB::table('site_media_watermark_presets')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Arshida Text',
            'kind' => 'text',
            'level' => 'light',
            'text' => 'ARSHIDA',
            'config' => json_encode(['opacity' => 0.4, 'position' => 'bottom-right', 'font_size' => 14, 'color' => '#ffffff']),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/watermark', [
            'preset_id' => $presetId,
        ])->assertOk()->assertJsonPath('width', 100)->assertJsonPath('height', 80);

        self::assertSame($before->original_path, DB::table('site_media_assets')->where('id', $assetId)->value('original_path'));
        self::assertSame($before->checksum_sha256, DB::table('site_media_assets')->where('id', $assetId)->value('checksum_sha256'));
        self::assertDatabaseHas('site_media_derivatives', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'variant' => 'watermarked',
            'mime_type' => 'image/webp',
            'watermark_preset_key' => (string) $presetId,
            'status' => 'ready',
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.watermark.applied',
        ]);
    }

    public function test_image_watermark_uses_only_same_library_logo_and_keeps_original_clean(): void
    {
        [$owner, $tenantId] = $this->owner('media-watermark-image@example.com');
        $baseUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('watermark-base.png', 120, 90)->mimeType('image/png'),
        ])->assertCreated();
        $baseId = (int) $baseUpload->json('asset.id');
        $baseBefore = DB::table('site_media_assets')->where('id', $baseId)->first();

        $logoUpload = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('watermark-logo.png', 24, 24)->mimeType('image/png'),
        ])->assertCreated();
        $logoId = (int) $logoUpload->json('asset.id');

        $presetId = DB::table('site_media_watermark_presets')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Arshida Logo',
            'kind' => 'image',
            'level' => 'super_light',
            'text' => null,
            'logo_asset_id' => $logoId,
            'config' => json_encode(['opacity' => 0.35, 'scale' => 0.15, 'placement' => 'center']),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/media/site/assets/'.$baseId.'/watermark', [
            'preset_id' => $presetId,
        ])->assertOk()->assertJsonPath('width', 120)->assertJsonPath('height', 90);

        self::assertSame($baseBefore->original_path, DB::table('site_media_assets')->where('id', $baseId)->value('original_path'));
        self::assertDatabaseHas('site_media_derivatives', [
            'tenant_id' => $tenantId,
            'asset_id' => $baseId,
            'variant' => 'watermarked',
            'watermark_preset_key' => (string) $presetId,
            'status' => 'ready',
        ]);
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Image Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
