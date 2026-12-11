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

final class MediaWatermarkPresetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_site_watermark_preset_crud_is_tenant_scoped_and_versioned(): void
    {
        [$owner, $tenantId] = $this->owner('watermark-preset-site@example.com');

        $created = $this->actingAs($owner)->postJson('/api/v1/media/site/watermark-presets', [
            'name' => 'Brand mark',
            'kind' => 'text',
            'level' => 'light',
            'text' => 'ARSHIDA',
            'config' => ['opacity' => 0.3, 'scale' => 0.2, 'placement' => 'bottom-right'],
            'is_default' => true,
        ])->assertCreated()->assertJsonPath('preset.name', 'Brand mark');

        $id = (int) $created->json('preset.id');
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'watermark.preset.created',
        ]);

        $this->getJson('/api/v1/media/site/watermark-presets')
            ->assertOk()->assertJsonPath('presets.0.id', $id);

        $this->patchJson('/api/v1/media/site/watermark-presets/'.$id, [
            'name' => 'Updated brand mark',
            'config' => ['opacity' => 0.5],
        ])->assertOk()->assertJsonPath('preset.name', 'Updated brand mark')
            ->assertJsonPath('preset.config_version', 2);

        $this->deleteJson('/api/v1/media/site/watermark-presets/'.$id)
            ->assertOk();
        self::assertDatabaseMissing('site_media_watermark_presets', ['id' => $id]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'action' => 'watermark.preset.deleted',
        ]);
    }

    public function test_site_watermark_preset_cannot_reference_a_logo_from_another_tenant(): void
    {
        [$first] = $this->owner('watermark-preset-logo-first@example.com');
        [$second] = $this->owner('watermark-preset-logo-second@example.com');

        $logo = $this->actingAs($first)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('foreign-logo.png', 32, 32)->mimeType('image/png'),
        ])->assertCreated();
        $logoId = (int) $logo->json('asset.id');

        $this->actingAs($second)->postJson('/api/v1/media/site/watermark-presets', [
            'name' => 'Foreign logo',
            'kind' => 'image',
            'level' => 'light',
            'logo_asset_id' => $logoId,
        ])->assertUnprocessable();
    }

    public function test_user_media_cannot_create_or_manage_watermarks(): void
    {
        [$owner] = $this->owner('watermark-preset-user-first@example.com');

        $this->actingAs($owner)->postJson('/api/v1/media/user/watermark-presets', [
            'name' => 'Personal mark',
            'kind' => 'text',
            'level' => 'super_light',
            'text' => 'AM',
        ])->assertNotFound();

        $this->actingAs($owner)->getJson('/api/v1/media/user/watermark-presets')
            ->assertNotFound();

        $this->actingAs($owner)->postJson('/api/v1/media/user/assets/1/watermark', [
            'preset_id' => 1,
        ])->assertNotFound();

        self::assertDatabaseCount('user_media_watermark_presets', 0);
    }

    public function test_user_gallery_cannot_apply_or_preview_a_watermark(): void
    {
        [$owner] = $this->owner('watermark-user-apply@example.com');
        $asset = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('user-watermark-source.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $asset->json('asset.id');

        $this->actingAs($owner)->postJson('/api/v1/media/user/assets/'.$assetId.'/watermark', [
            'preset_id' => 1,
        ])->assertNotFound();

        $this->actingAs($owner)->postJson('/api/v1/media/user/watermark-preview', [
            'asset_id' => $assetId,
            'kind' => 'text',
            'level' => 'light',
            'text' => 'MUST NOT APPLY',
        ])->assertNotFound();

        self::assertDatabaseCount('user_media_watermark_presets', 0);
        self::assertDatabaseCount('user_media_derivatives', 0);
    }

    public function test_watermark_preview_returns_webp_without_creating_derivatives_or_audit_events(): void
    {
        [$owner, $tenantId] = $this->owner('watermark-preview@example.com');
        $asset = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('preview-source.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $asset->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();
        $auditCount = DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->count();

        $response = $this->post('/api/v1/media/site/watermark-preview', [
            'asset_id' => $assetId,
            'kind' => 'text',
            'level' => 'light',
            'text' => 'ARSHIDA',
            'config' => ['opacity' => 0.3, 'scale' => 0.2, 'placement' => 'bottom-right'],
        ]);

        $response->assertOk();
        self::assertSame('image/webp', $response->headers->get('Content-Type'));
        self::assertSame($before->original_path, DB::table('site_media_assets')->where('id', $assetId)->value('original_path'));
        self::assertSame(0, DB::table('site_media_derivatives')->where('tenant_id', $tenantId)->where('asset_id', $assetId)->count());
        self::assertSame($auditCount, DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->count());
    }

    public function test_invalid_image_preview_uses_the_standard_media_error_envelope(): void
    {
        [$owner] = $this->owner('watermark-preview-invalid-image@example.com');
        $asset = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('invalid-preview-source.png', 80, 60)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $asset->json('asset.id');
        $path = (string) DB::table('site_media_assets')->where('id', $assetId)->value('original_path');

        Storage::disk('media_private')->put($path, 'not-a-valid-image');

        $this->actingAs($owner)->postJson('/api/v1/media/site/watermark-preview', [
            'asset_id' => $assetId,
            'kind' => 'text',
            'level' => 'light',
            'text' => 'ARSHIDA',
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'MEDIA_IMAGE_PREVIEW_REJECTED')
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
    }

    public function test_watermark_preset_cannot_be_deleted_while_derivatives_reference_it(): void
    {
        [$owner, $tenantId] = $this->owner('watermark-preset-referenced@example.com');

        $created = $this->actingAs($owner)->postJson('/api/v1/media/site/watermark-presets', [
            'name' => 'Protected mark',
            'kind' => 'text',
            'level' => 'light',
            'text' => 'ARSHIDA',
        ])->assertCreated();
        $id = (int) $created->json('preset.id');
        $asset = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('watermarked-source.png', 40, 40)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $asset->json('asset.id');

        DB::table('site_media_derivatives')->insert([
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'version_id' => null,
            'variant' => 'watermarked',
            'mime_type' => 'image/webp',
            'width' => 20,
            'height' => 20,
            'storage_disk' => 'media_private',
            'storage_path' => 'site-media/test/watermarked.webp',
            'checksum_sha256' => hash('sha256', 'watermarked'),
            'watermark_preset_key' => (string) $id,
            'status' => 'ready',
            'created_at' => now(),
        ]);

        $this->deleteJson('/api/v1/media/site/watermark-presets/'.$id)
            ->assertStatus(409);
        self::assertDatabaseHas('site_media_watermark_presets', ['id' => $id]);
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Preset Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
