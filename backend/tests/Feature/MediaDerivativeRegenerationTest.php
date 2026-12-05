<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class MediaDerivativeRegenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_dry_run_is_non_destructive_and_apply_rebuilds_site_and_user_derivatives_idempotently(): void
    {
        [$owner, $tenantId] = $this->owner('media-derivative-regeneration@example.com');

        foreach (['site', 'user'] as $library) {
            $upload = $this->actingAs($owner)->postJson('/api/v1/media/'.$library.'/assets', [
                'file' => UploadedFile::fake()->image('regenerate-'.$library.'.png', 2400, 1600)->mimeType('image/png'),
            ])->assertCreated();

            $assetId = (int) $upload->json('asset.id');
            $assetTable = $library.'_media_assets';
            $derivativeTable = $library.'_media_derivatives';
            $asset = DB::table($assetTable)->where('id', $assetId)->first();
            self::assertNotNull($asset);

            $medium = DB::table($derivativeTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('variant', 'medium')
                ->whereNull('version_id')
                ->whereNull('watermark_preset_key')
                ->first();
            self::assertNotNull($medium);

            DB::table($derivativeTable)->where('id', $medium->id)->update(['width' => 1]);
            Storage::disk('media_private')->assertExists((string) $medium->storage_path);
            $originalPath = (string) $asset->original_path;
            $originalChecksum = (string) $asset->checksum_sha256;

            Artisan::call('media:derivatives-regenerate', ['--library' => $library, '--batch' => 10]);
            self::assertSame(1, (int) DB::table($derivativeTable)->where('id', $medium->id)->value('width'));
            Storage::disk('media_private')->assertExists((string) $medium->storage_path);

            Artisan::call('media:derivatives-regenerate', ['--library' => $library, '--batch' => 10, '--apply' => true]);

            $rebuilt = DB::table($derivativeTable)
                ->where('tenant_id', $tenantId)
                ->where('asset_id', $assetId)
                ->where('variant', 'medium')
                ->whereNull('version_id')
                ->whereNull('watermark_preset_key')
                ->first();

            self::assertNotNull($rebuilt);
            self::assertSame(960, (int) $rebuilt->width);
            self::assertSame(640, (int) $rebuilt->height);
            self::assertNotSame((int) $medium->id, (int) $rebuilt->id);
            Storage::disk('media_private')->assertExists((string) $rebuilt->storage_path);
            Storage::disk('media_private')->assertMissing((string) $medium->storage_path);

            $after = DB::table($assetTable)->where('id', $assetId)->first();
            self::assertNotNull($after);
            self::assertSame($originalPath, (string) $after->original_path);
            self::assertSame($originalChecksum, (string) $after->checksum_sha256);
            self::assertDatabaseHas($library.'_media_audit_events', [
                'tenant_id' => $tenantId,
                'asset_id' => $assetId,
                'action' => 'asset.derivatives_regenerated',
            ]);

            $derivativeCount = DB::table($derivativeTable)->where('asset_id', $assetId)->count();
            Artisan::call('media:derivatives-regenerate', ['--library' => $library, '--batch' => 10, '--apply' => true]);
            self::assertSame($derivativeCount, DB::table($derivativeTable)->where('asset_id', $assetId)->count());
        }
    }

    public function test_regeneration_refuses_to_modify_derivatives_when_original_checksum_is_invalid(): void
    {
        [$owner, $tenantId] = $this->owner('media-derivative-corrupt-original@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('corrupt-original.png', 2400, 1600)->mimeType('image/png'),
        ])->assertCreated();

        $assetId = (int) $upload->json('asset.id');
        $asset = DB::table('site_media_assets')->where('id', $assetId)->first();
        self::assertNotNull($asset);
        $medium = DB::table('site_media_derivatives')->where('asset_id', $assetId)->where('variant', 'medium')->first();
        self::assertNotNull($medium);

        DB::table('site_media_derivatives')->where('id', $medium->id)->update(['width' => 1]);
        DB::table('site_media_assets')->where('id', $assetId)->update(['checksum_sha256' => str_repeat('0', 64)]);

        Artisan::call('media:derivatives-regenerate', ['--library' => 'site', '--apply' => true]);

        self::assertDatabaseHas('site_media_derivatives', ['id' => $medium->id, 'asset_id' => $assetId]);
        Storage::disk('media_private')->assertExists((string) $medium->storage_path);
        self::assertDatabaseMissing('site_media_audit_events', [
            'tenant_id' => $tenantId,
            'asset_id' => $assetId,
            'action' => 'asset.derivatives_regenerated',
        ]);
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Derivative Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
