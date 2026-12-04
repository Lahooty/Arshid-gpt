<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Asset\Application\Services\MediaConversionExecutor;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\Support\FakeMediaConversionExecutor;
use Tests\TestCase;

final class MediaVideoOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_video_crop_replaces_asset_and_preserves_previous_version(): void
    {
        [$owner, $tenantId] = $this->owner('media-video-crop-save@example.com');
        $source = $this->mp4Bytes();
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('clip.mp4', $source),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor($this->mp4Bytes(), 'cropped.mp4', '80x60'));

        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/video-crop', [
            'x' => 2,
            'y' => 2,
            'width' => 40,
            'height' => 30,
            'operation' => 'save',
        ])->assertOk()
            ->assertJsonPath('width', 40)
            ->assertJsonPath('height', 30);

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
        self::assertDatabaseHas('site_media_derivatives', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'variant' => 'cropped_video',
            'width' => 40,
            'height' => 30,
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.video_crop.saved',
        ]);
    }

    public function test_video_crop_save_and_copy_keeps_source_asset_unchanged(): void
    {
        [$owner] = $this->owner('media-video-crop-copy@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('clip-copy.mp4', $this->mp4Bytes()),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor($this->mp4Bytes(), 'cropped.mp4', '80x60'));
        $response = $this->postJson('/api/v1/media/site/assets/'.$assetId.'/video-crop', [
            'x' => 0,
            'y' => 0,
            'width' => 32,
            'height' => 24,
            'operation' => 'save_and_copy',
        ])->assertOk();

        $newId = (int) $response->json('asset_id');
        self::assertNotSame($assetId, $newId);
        self::assertDatabaseHas('site_media_assets', [
            'id' => $assetId,
            'original_path' => $before->original_path,
            'checksum_sha256' => $before->checksum_sha256,
        ]);
        self::assertDatabaseHas('site_media_assets', [
            'id' => $newId,
            'tenant_id' => $before->tenant_id,
            'width' => 32,
            'height' => 24,
        ]);
        self::assertDatabaseHas('site_media_asset_versions', ['asset_id' => $newId, 'version_number' => 1]);
    }

    public function test_video_crop_rejects_out_of_bounds_rectangle(): void
    {
        [$owner] = $this->owner('media-video-crop-bounds@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('clip-bounds.mp4', $this->mp4Bytes()),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor($this->mp4Bytes(), 'cropped.mp4', '80x60'));
        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/video-crop', [
            'x' => 60,
            'y' => 0,
            'width' => 30,
            'height' => 20,
            'operation' => 'save',
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'MEDIA_VIDEO_CROP_REJECTED')
            ->assertJsonPath('error.message', 'محدوده برش خارج از ابعاد ویدئو است.');
    }

    public function test_video_watermark_creates_a_derivative_and_keeps_original_asset_unchanged(): void
    {
        [$owner, $tenantId] = $this->owner('media-video-watermark@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('watermark-clip.mp4', $this->mp4Bytes()),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $before = DB::table('site_media_assets')->where('id', $assetId)->first();

        DB::table('site_media_processing_settings')->insert([
            'tenant_id' => $tenantId,
            'configuration' => json_encode([
                'media_types' => [
                    'videos' => [
                        'enabled' => true,
                        'processing' => [
                            'enabled' => true,
                            'watermark' => ['enabled' => true, 'mode' => 'soft'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'revision' => 1,
            'updated_by_user_id' => (int) $owner->getAuthIdentifier(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $presetId = DB::table('site_media_watermark_presets')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => 'Video watermark',
            'kind' => 'text',
            'level' => 'light',
            'text' => 'ARSHIDA',
            'config' => json_encode(['opacity' => 0.4, 'scale' => 0.15, 'placement' => 'bottom-right']),
            'is_default' => false,
            'config_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor($this->mp4Bytes(), 'watermarked.mp4', '80x60'));
        $this->postJson('/api/v1/media/site/assets/'.$assetId.'/video-watermark', [
            'preset_id' => $presetId,
        ])->assertOk()
            ->assertJsonPath('variant', 'watermarked_video')
            ->assertJsonPath('width', 80)
            ->assertJsonPath('height', 60);

        self::assertSame($before->original_path, DB::table('site_media_assets')->where('id', $assetId)->value('original_path'));
        self::assertSame($before->checksum_sha256, DB::table('site_media_assets')->where('id', $assetId)->value('checksum_sha256'));
        self::assertDatabaseHas('site_media_derivatives', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'variant' => 'watermarked_video',
            'mime_type' => 'video/mp4',
            'watermark_preset_key' => (string) $presetId,
            'status' => 'ready',
        ]);
        self::assertDatabaseHas('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.video_watermark.applied',
        ]);
    }

    private function mp4Bytes(): string
    {
        return pack('N', 24).'ftypisom'.pack('N', 0x200).'isomiso2';
    }

    /**
     * @return array{0: User, 1: string}
     */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Video Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
