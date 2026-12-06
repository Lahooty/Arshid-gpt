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

final class SiteMediaProcessingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_owner_can_read_default_media_processing_configuration(): void
    {
        [$owner] = $this->owner('media-policy-read@example.com');

        $this->actingAs($owner)->getJson('/api/v1/settings/media')
            ->assertOk()
            ->assertJsonPath('revision', 0)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.media_types.images.enabled', true)
            ->assertJsonPath('data.media_types.videos.crop.enabled', true)
            ->assertJsonPath('data.media_types.documents.crop.enabled', false)
            ->assertJsonPath('data.media_types.images.conversion.enabled', true)
            ->assertJsonPath('data.media_types.images.conversion.target_format', 'webp')
            ->assertJsonPath('data.media_types.images.upload.excluded_extensions.0', 'svg')
            ->assertJsonPath('data.media_types.images.processing.derivatives.variants.full.width', 2400)
            ->assertJsonPath('data.media_types.images.processing.derivatives.variants.thumbnail_list.width', 96);
    }

    public function test_parent_switch_gates_children_without_overwriting_saved_child_preferences(): void
    {
        [$owner, $tenantId] = $this->owner('media-policy-inheritance@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['images']['enabled'] = false;
        $configuration['media_types']['images']['conversion']['enabled'] = true;
        $configuration['media_types']['images']['processing']['enabled'] = true;
        $configuration['media_types']['images']['processing']['watermark']['enabled'] = true;

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk()->assertJsonPath('revision', 1)
            ->assertJsonPath('effective.media_types.images.enabled', false)
            ->assertJsonPath('effective.media_types.images.conversion.effective_enabled', false)
            ->assertJsonPath('effective.media_types.images.processing.watermark.effective_enabled', false);

        $stored = json_decode((string) DB::table('site_media_processing_settings')->where('tenant_id', $tenantId)->value('configuration'), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($stored['media_types']['images']['conversion']['enabled']);
        self::assertTrue($stored['media_types']['images']['processing']['watermark']['enabled']);
    }

    public function test_stale_revision_is_rejected_and_each_successful_change_is_audited(): void
    {
        [$owner, $tenantId] = $this->owner('media-policy-conflict@example.com');
        $configuration = $this->configuration();

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk()->assertJsonPath('revision', 1);

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertStatus(409)->assertJsonPath('error.code', 'MEDIA_SETTINGS_CONFLICT');

        self::assertSame(1, DB::table('site_media_processing_setting_events')->where('tenant_id', $tenantId)->count());
    }

    public function test_disabled_media_upload_policy_is_enforced_by_the_upload_endpoint(): void
    {
        [$owner] = $this->owner('media-policy-upload-disabled@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['images']['upload']['enabled'] = false;

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('blocked.png', 64, 64)->mimeType('image/png'),
        ])->assertForbidden()->assertJsonPath('error.code', 'MEDIA_UPLOAD_DISABLED');
    }

    public function test_image_can_be_saved_without_conversion_when_policy_disables_it(): void
    {
        [$owner] = $this->owner('media-policy-preserve-image@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['images']['conversion'] = [
            'enabled' => false,
            'mode' => 'preserve',
            'target_format' => null,
            'excluded_extensions' => [],
        ];
        $configuration['media_types']['images']['processing']['derivatives']['enabled'] = false;

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $response = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('preserved.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();

        $response->assertJsonPath('asset.mime_type', 'image/png')
            ->assertJsonPath('asset.extension', 'png');
    }

    public function test_image_derivative_dimensions_follow_the_saved_media_policy(): void
    {
        [$owner, $tenantId] = $this->owner('media-policy-derivative-sizes@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['images']['conversion'] = [
            'enabled' => false,
            'mode' => 'preserve',
            'target_format' => null,
            'excluded_extensions' => [],
        ];
        $configuration['media_types']['images']['processing']['derivatives'] = [
            'enabled' => true,
            'variants' => [
                'product_main' => ['enabled' => true, 'width' => 600, 'height' => 450, 'quality' => 90],
                'full' => ['enabled' => true, 'width' => 800, 'height' => 600, 'quality' => 90],
                'medium' => ['enabled' => true, 'width' => 400, 'height' => 300, 'quality' => 85],
                'small' => ['enabled' => true, 'width' => 200, 'height' => 150, 'quality' => 80],
                'thumbnail_grid' => ['enabled' => true, 'width' => 100, 'height' => 75],
                'thumbnail_list' => ['enabled' => true, 'width' => 50, 'height' => 38],
            ],
        ];

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $response = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('variants.png', 1600, 1200)->mimeType('image/png'),
        ])->assertCreated();

        $assetId = (int) $response->json('asset.id');
        $variants = DB::table('site_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->pluck('width', 'variant')
            ->all();

        self::assertSame(600, (int) $variants['product_main']);
        self::assertSame(800, (int) $variants['large']);
        self::assertSame(400, (int) $variants['medium']);
        self::assertSame(200, (int) $variants['small']);
        self::assertSame(100, (int) $variants['thumbnail']);
        self::assertSame(50, (int) $variants['thumbnail_list']);
    }

    public function test_video_audio_and_document_conversion_targets_are_accepted_and_invalid_targets_rejected(): void
    {
        [$owner] = $this->owner('media-policy-conversion-targets@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['videos']['conversion'] = ['enabled' => true, 'mode' => 'convert', 'target_format' => 'mp4', 'excluded_extensions' => []];
        $configuration['media_types']['audio']['conversion'] = ['enabled' => true, 'mode' => 'convert', 'target_format' => 'mp3', 'excluded_extensions' => []];
        $configuration['media_types']['documents']['conversion'] = ['enabled' => true, 'mode' => 'convert', 'target_format' => 'pdf', 'excluded_extensions' => []];

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $configuration['media_types']['audio']['conversion']['target_format'] = 'pdf';
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 1,
            'configuration' => $configuration,
        ])->assertUnprocessable();
    }

    public function test_document_upload_uses_the_saved_conversion_policy(): void
    {
        [$owner] = $this->owner('media-policy-document-conversion@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['conversion'] = [
            'enabled' => true,
            'mode' => 'convert',
            'target_format' => 'pdf',
            'excluded_extensions' => [],
        ];
        $configuration['media_types']['documents']['error_handling']['failure_action'] = 'reject_upload';

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
        $executor = new FakeMediaConversionExecutor($pdf, 'source.pdf');
        $this->app->instance(MediaConversionExecutor::class, $executor);

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('meeting-notes.txt', 'Meeting notes for conversion.'),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'application/pdf')
            ->assertJsonPath('asset.extension', 'pdf');
    }

    public function test_video_upload_uses_the_saved_conversion_policy(): void
    {
        [$owner] = $this->owner('media-policy-video-conversion@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['videos']['conversion'] = [
            'enabled' => true, 'mode' => 'convert', 'target_format' => 'mp4', 'excluded_extensions' => [],
        ];
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $mp4 = pack('N', 24).'ftypisom'.pack('N', 0x200).'isomiso2';
        $executor = new FakeMediaConversionExecutor($mp4, 'output.mp4');
        $this->app->instance(MediaConversionExecutor::class, $executor);

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('source.mp4', $mp4),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'video/mp4')
            ->assertJsonPath('asset.extension', 'mp4');
    }

    public function test_audio_upload_uses_the_saved_conversion_policy(): void
    {
        [$owner] = $this->owner('media-policy-audio-conversion@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['audio']['conversion'] = [
            'enabled' => true, 'mode' => 'convert', 'target_format' => 'mp3', 'excluded_extensions' => [],
        ];
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $mp3 = "\xFF\xFB\x90\x64".str_repeat("\x00", 413);
        $executor = new FakeMediaConversionExecutor($mp3, 'output.mp3');
        $this->app->instance(MediaConversionExecutor::class, $executor);

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('source.mp3', $mp3),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'audio/mpeg')
            ->assertJsonPath('asset.extension', 'mp3');
    }

    public function test_document_conversion_is_skipped_when_conversion_is_disabled(): void
    {
        [$owner] = $this->owner('media-policy-conversion-disabled@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['conversion'] = [
            'enabled' => false, 'mode' => 'convert', 'target_format' => 'pdf', 'excluded_extensions' => [],
        ];
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor('', '', failureMessage: 'Disabled conversion must not invoke the executor.'));

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('disabled.txt', 'Keep this source unchanged.'),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'text/plain')
            ->assertJsonPath('asset.extension', 'txt');
    }

    public function test_document_preserve_mode_skips_conversion_even_when_enabled(): void
    {
        [$owner] = $this->owner('media-policy-conversion-preserve@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['conversion'] = [
            'enabled' => true, 'mode' => 'preserve', 'target_format' => null, 'excluded_extensions' => [],
        ];
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor('', '', failureMessage: 'Preserve mode must not invoke the executor.'));

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('preserved.txt', 'Preserve this source unchanged.'),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'text/plain')
            ->assertJsonPath('asset.extension', 'txt');
    }

    public function test_conversion_failure_keeps_the_verified_original_when_configured(): void
    {
        [$owner, $tenantId] = $this->owner('media-policy-conversion-keep-original@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['conversion'] = [
            'enabled' => true, 'mode' => 'convert', 'target_format' => 'pdf', 'excluded_extensions' => [],
        ];
        $configuration['media_types']['documents']['error_handling']['failure_action'] = 'keep_original';
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor('', '', failureMessage: 'Simulated conversion failure.'));

        $source = 'Original document must remain intact.';
        $response = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('original.txt', $source),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'text/plain')
            ->assertJsonPath('asset.extension', 'txt');

        $asset = DB::table('site_media_assets')
            ->where('tenant_id', $tenantId)
            ->where('id', (int) $response->json('asset.id'))
            ->first();
        self::assertNotNull($asset);
        self::assertSame($source, Storage::disk('media_private')->get((string) $asset->original_path));
        self::assertSame(hash('sha256', $source), $asset->source_checksum_sha256);
        self::assertSame($asset->source_checksum_sha256, $asset->checksum_sha256);
    }

    public function test_conversion_failure_rejects_upload_when_configured(): void
    {
        [$owner, $tenantId] = $this->owner('media-policy-conversion-reject@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['conversion'] = [
            'enabled' => true, 'mode' => 'convert', 'target_format' => 'pdf', 'excluded_extensions' => [],
        ];
        $configuration['media_types']['documents']['error_handling']['failure_action'] = 'reject_upload';
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor('', '', failureMessage: 'Simulated conversion failure.'));

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('rejected.txt', 'Reject this source after conversion fails.'),
        ])->assertUnprocessable()->assertJsonPath('error.code', 'FILE_PROCESSING_FAILED');

        self::assertSame(0, DB::table('site_media_assets')->where('tenant_id', $tenantId)->count());
        self::assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_excluded_document_extension_skips_conversion_and_preserves_source(): void
    {
        [$owner] = $this->owner('media-policy-conversion-excluded@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['conversion'] = [
            'enabled' => true, 'mode' => 'convert', 'target_format' => 'pdf', 'excluded_extensions' => ['txt'],
        ];
        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk();

        $this->app->instance(MediaConversionExecutor::class, new FakeMediaConversionExecutor('', '', failureMessage: 'Excluded files must never reach the converter.'));

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('excluded.txt', 'This extension is excluded.'),
        ])->assertCreated()
            ->assertJsonPath('asset.mime_type', 'text/plain')
            ->assertJsonPath('asset.extension', 'txt');
    }

    public function test_invalid_upload_policy_is_rejected(): void
    {
        [$owner] = $this->owner('media-policy-invalid@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['documents']['upload']['mode'] = 'execute-anything';

        $this->actingAs($owner)->putJson('/api/v1/settings/media', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertUnprocessable();
    }

    /** @return array<string, mixed> */
    private function configuration(): array
    {
        $type = static fn (): array => [
            'enabled' => true,
            'upload' => ['enabled' => true, 'mode' => 'allow_all', 'allowed_extensions' => [], 'excluded_extensions' => []],
            'conversion' => ['enabled' => false, 'mode' => 'preserve', 'target_format' => null, 'excluded_extensions' => []],
            'processing' => [
                'enabled' => true,
                'watermark' => ['enabled' => false, 'mode' => 'soft'],
                'derivatives' => ['enabled' => true, 'variants' => ['thumbnail_grid' => ['enabled' => true, 'width' => 320, 'height' => 320]]],
            ],
            'crop' => ['enabled' => false, 'mode' => 'free', 'aspect_ratio' => 'original', 'width' => null, 'height' => null, 'preserve_original' => true],
            'error_handling' => ['enabled' => true, 'failure_action' => 'keep_original', 'retry_count' => 1],
        ];

        return ['version' => 1, 'media_types' => [
            'images' => $type(), 'documents' => $type(), 'videos' => $type(), 'audio' => $type(), 'other' => $type(),
        ]];
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Policy Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }

    public function test_crop_ratio_contract_accepts_all_supported_ratios_and_rejects_legacy_ratio_for_both_libraries(): void
    {
        [$owner] = $this->owner('media-policy-crop-ratios@example.com');

        foreach (['site', 'user'] as $library) {
            $configuration = $this->configuration();
            $configuration['media_types']['images']['crop']['aspect_ratio'] = '3:4';
            $configuration['media_types']['images']['crop']['mode'] = 'fixed';
            $configuration['media_types']['videos']['crop']['aspect_ratio'] = '9:16';
            $configuration['media_types']['videos']['crop']['mode'] = 'fixed';

            $this->actingAs($owner)->putJson('/api/v1/settings/media?library='.$library, [
                'revision' => 0,
                'configuration' => $configuration,
            ])->assertOk();

            $configuration['media_types']['images']['crop']['aspect_ratio'] = '3:2';
            $this->actingAs($owner)->putJson('/api/v1/settings/media?library='.$library, [
                'revision' => 1,
                'configuration' => $configuration,
            ])->assertUnprocessable();
        }
    }

    public function test_personal_media_processing_policy_is_independent_from_site_policy_and_enforced_on_upload(): void
    {
        [$owner, $tenantId] = $this->owner('personal-media-policy-isolation@example.com');
        $configuration = $this->configuration();
        $configuration['media_types']['images']['upload']['enabled'] = false;

        $this->actingAs($owner)->putJson('/api/v1/settings/media?library=user', [
            'revision' => 0,
            'configuration' => $configuration,
        ])->assertOk()->assertJsonPath('revision', 1);

        $this->actingAs($owner)->getJson('/api/v1/settings/media?library=user')
            ->assertOk()
            ->assertJsonPath('data.media_types.images.upload.enabled', false);

        $this->actingAs($owner)->getJson('/api/v1/settings/media?library=site')
            ->assertOk()
            ->assertJsonPath('data.media_types.images.upload.enabled', true);

        self::assertSame(1, DB::table('user_media_processing_setting_events')->where('tenant_id', $tenantId)->count());
        self::assertSame(0, DB::table('site_media_processing_setting_events')->where('tenant_id', $tenantId)->count());

        $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('personal-blocked.png', 64, 64)->mimeType('image/png'),
        ])->assertForbidden()->assertJsonPath('error.code', 'MEDIA_UPLOAD_DISABLED');

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('site-allowed.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();
    }
}
