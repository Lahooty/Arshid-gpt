<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PurgeMediaAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ContentPageMediaUsageSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_content_page_save_update_and_delete_keep_site_media_usages_synchronized(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Content Media Owner',
            'content-media-usage@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);
        DB::table('tenant_site_seo')->insert([
            'tenant_id' => $tenantId,
            'default_title' => 'Site-wide SEO defaults',
            'default_description' => 'Editorial defaults must outlive an individual page.',
            'indexable' => true,
            'follow_links' => true,
            'twitter_card' => 'summary_large_image',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $firstUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('content-first.txt', 'content first'),
        ])->assertCreated();
        $firstAssetId = (int) $firstUpload->json('asset.id');
        $secondUpload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('content-second.txt', 'content second'),
        ])->assertCreated();
        $secondAssetId = (int) $secondUpload->json('asset.id');

        $payload = [
            'title' => 'Gallery content',
            'slug' => 'gallery-content',
            'status' => 'draft',
            'blocks' => [['type' => 'gallery', 'data' => ['images' => [['asset_id' => $firstAssetId]]]]],
        ];
        $created = $this->actingAs($owner)->postJson('/api/v1/content/pages', $payload)->assertCreated();
        $pageId = (int) $created->json('page.id');

        self::assertDatabaseHas('site_media_usages', [
            'tenant_id' => $tenantId,
            'asset_id' => $firstAssetId,
            'content_type' => 'content_page',
            'content_id' => (string) $pageId,
        ]);

        DB::table('site_media_assets')->where('id', $firstAssetId)->update(['deleted_at' => now()->subDays(31)]);
        (new PurgeMediaAsset('site', $tenantId, (int) $owner->id, $firstAssetId, 'content-page-reference-test'))->handle();
        self::assertDatabaseHas('media_asset_purge_operations', [
            'library' => 'site',
            'asset_id' => $firstAssetId,
            'status' => 'blocked',
        ]);

        $payload['blocks'] = [['type' => 'gallery', 'data' => ['asset_ids' => [$secondAssetId]]]];
        $this->actingAs($owner)->patchJson('/api/v1/content/pages/'.$pageId, $payload)->assertOk();

        self::assertDatabaseMissing('site_media_usages', [
            'tenant_id' => $tenantId,
            'asset_id' => $firstAssetId,
            'content_type' => 'content_page',
            'content_id' => (string) $pageId,
        ]);
        self::assertDatabaseHas('site_media_usages', [
            'tenant_id' => $tenantId,
            'asset_id' => $secondAssetId,
            'content_type' => 'content_page',
            'content_id' => (string) $pageId,
        ]);

        $this->actingAs($owner)->deleteJson('/api/v1/content/pages/'.$pageId)->assertOk();
        self::assertDatabaseMissing('site_media_usages', [
            'tenant_id' => $tenantId,
            'asset_id' => $secondAssetId,
            'content_type' => 'content_page',
            'content_id' => (string) $pageId,
        ]);
        self::assertDatabaseHas('tenant_site_seo', [
            'tenant_id' => $tenantId,
            'default_title' => 'Site-wide SEO defaults',
        ]);
    }
}
