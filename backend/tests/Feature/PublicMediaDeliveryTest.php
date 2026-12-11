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
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class PublicMediaDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_site_image_is_delivered_for_the_registered_site_domain_without_admin_authentication(): void
    {
        [$owner, $tenantId] = $this->owner('public-media-delivery@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('public-image.png', 640, 480)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->publishImageUsage($owner, $assetId);

        $derivative = DB::table('site_media_derivatives')
            ->where('tenant_id', $tenantId)
            ->where('asset_id', $assetId)
            ->where('variant', 'thumbnail')
            ->where('status', 'ready')
            ->first();
        self::assertNotNull($derivative);
        $expectedBytes = Storage::disk('media_private')->get((string) $derivative->storage_path);

        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => 'shop.example.test',
            'is_primary' => true,
            'https_only' => true,
            'verification_method' => 'dns',
            'verification_token' => 'test-verification-token',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->app['auth']->guard()->logout();

        $response = $this->withHeader('X-Site-Domain', 'SHOP.EXAMPLE.TEST:443')
            ->get('/api/v1/public/media/'.$assetId.'?variant=thumbnail')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'inline')
            ->assertHeader('Vary', 'X-Site-Domain');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        self::assertStringContainsString('public', $cacheControl);
        self::assertStringContainsString('max-age=300', $cacheControl);
        self::assertStringContainsString('stale-while-revalidate=600', $cacheControl);
        self::assertSame($expectedBytes, $response->streamedContent());
        self::assertNotEmpty($response->headers->get('ETag'));

        $this->withHeader('X-Site-Domain', 'shop.example.test')
            ->withHeader('If-None-Match', (string) $response->headers->get('ETag'))
            ->get('/api/v1/public/media/'.$assetId.'?variant=thumbnail')
            ->assertStatus(304);
    }

    public function test_public_media_lookup_does_not_cross_tenant_boundaries(): void
    {
        [$owner, $tenantId] = $this->owner('public-media-tenant-a@example.com');
        [, $otherTenantId] = $this->owner('public-media-tenant-b@example.com');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('tenant-a.png', 320, 240)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');
        $this->publishImageUsage($owner, $assetId);

        foreach ([[$tenantId, 'a.example.test'], [$otherTenantId, 'b.example.test']] as [$domainTenant, $hostname]) {
            DB::table('tenant_site_domains')->insert([
                'tenant_id' => $domainTenant,
                'hostname' => $hostname,
                'is_primary' => true,
                'https_only' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->withHeader('X-Site-Domain', 'b.example.test')
            ->getJson('/api/v1/public/media/'.$assetId)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'PUBLIC_MEDIA_NOT_FOUND');
    }

    public function test_user_library_assets_are_never_exposed_by_the_public_site_media_route(): void
    {
        [$owner, $tenantId] = $this->owner('public-media-private-user@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('private-user-image.png', 96, 96)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => 'private-check.example.test',
            'is_primary' => true,
            'https_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeader('X-Site-Domain', 'private-check.example.test')
            ->getJson('/api/v1/public/media/'.$assetId)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'PUBLIC_MEDIA_NOT_FOUND');
    }

    public function test_image_referenced_only_by_a_draft_page_is_not_public(): void
    {
        [$owner, $tenantId] = $this->owner('public-media-draft-only@example.com');
        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('draft-only.png', 120, 80)->mimeType('image/png'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->actingAs($owner)->postJson('/api/v1/content/pages', [
            'title' => 'Draft media page',
            'slug' => 'draft-media-'.$assetId,
            'status' => 'draft',
            'blocks' => [[
                'type' => 'gallery',
                'data' => ['images' => [['asset_id' => $assetId]]],
            ]],
        ])->assertCreated();

        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => 'draft.example.test',
            'is_primary' => true,
            'https_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withHeader('X-Site-Domain', 'draft.example.test')
            ->getJson('/api/v1/public/media/'.$assetId)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'PUBLIC_MEDIA_NOT_FOUND');
    }

    public function test_unknown_site_domain_does_not_resolve_any_tenant_media(): void
    {
        [$owner] = $this->owner('public-media-unknown-domain@example.com');
        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->image('not-public.png', 120, 80)->mimeType('image/png'),
        ])->assertCreated();

        $this->withHeader('X-Site-Domain', 'not-registered.example.test')
            ->getJson('/api/v1/public/media/1')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'PUBLIC_SITE_NOT_FOUND');
    }

    private function publishImageUsage(User $owner, int $assetId): void
    {
        $this->actingAs($owner)->postJson('/api/v1/content/pages', [
            'title' => 'Published media page',
            'slug' => 'published-media-'.$assetId,
            'status' => 'published',
            'blocks' => [[
                'type' => 'gallery',
                'data' => ['images' => [['asset_id' => $assetId]]],
            ]],
        ])->assertCreated();
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Public Media Owner',
            $email,
            'password',
            SiteCountryCode::AZ,
        );
        $account = app(CurrentAccount::class)->forUser((int) $owner->id);
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::PERSONAL);

        return [$owner, $tenantId];
    }
}
