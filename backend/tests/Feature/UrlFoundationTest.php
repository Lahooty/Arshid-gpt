<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Url\Application\ShortLinkService;
use Modules\Url\Application\UrlIdentityService;
use Tests\TestCase;

final class UrlFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function registerTenantHost(string $tenantId, string $hostname = 'site.test'): string
    {
        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => $hostname,
            'is_primary' => true,
            'https_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $hostname;
    }

    public function test_slug_change_creates_a_301_redirect_without_changing_public_identity(): void
    {
        $tenantId = (string) Str::uuid();
        $service = app(UrlIdentityService::class);
        $identity = $service->register(
            $tenantId,
            'product',
            'product-123',
            'Blue Catheter',
        );

        $updated = $service->changeSlug(
            $tenantId,
            $identity->id,
            'Blue Catheter Plus',
        );

        self::assertSame($identity->publicId, $updated->publicId);
        self::assertSame(
            '/product/blue-catheter-plus/'.$identity->publicId,
            $updated->canonicalPath(),
        );

        $this->get(
            '/product/blue-catheter/'.$identity->publicId,
            ['Host' => $this->registerTenantHost($tenantId)],
        )
            ->assertStatus(301)
            ->assertRedirect('/product/blue-catheter-plus/'.$identity->publicId);
    }

    public function test_fallback_url_redirects_to_canonical_url(): void
    {
        $tenantId = (string) Str::uuid();
        $identity = app(UrlIdentityService::class)->register(
            $tenantId,
            'page',
            'page-123',
            'About Us',
        );

        $this->get(
            '/page/'.$identity->publicId,
            ['Host' => $this->registerTenantHost($tenantId)],
        )
            ->assertStatus(301)
            ->assertRedirect($identity->canonicalPath());
    }

    public function test_short_link_survives_slug_change_and_resolves_to_current_canonical_url(): void
    {
        $tenantId = (string) Str::uuid();
        $urls = app(UrlIdentityService::class);
        $identity = $urls->register(
            $tenantId,
            'article',
            'article-123',
            'Original Title',
        );

        $short = app(ShortLinkService::class)->create(
            $tenantId,
            $identity->id,
        );

        $urls->changeSlug(
            $tenantId,
            $identity->id,
            'Updated Title',
        );

        $this->get(
            '/s/'.$short->code,
            ['Host' => $this->registerTenantHost($tenantId)],
        )
            ->assertStatus(302)
            ->assertRedirect('/article/updated-title/'.$identity->publicId);
    }

    public function test_client_cannot_select_another_site_using_x_tenant_id(): void
    {
        $tenantId = (string) Str::uuid();
        $otherTenant = (string) Str::uuid();
        $identity = app(UrlIdentityService::class)->register(
            $tenantId,
            'page',
            'page-123',
            'Current Site',
        );

        $this->get(
            $identity->canonicalPath(),
            [
                'Host' => $this->registerTenantHost($tenantId),
                'X-Tenant-ID' => $otherTenant,
            ],
        )->assertOk();
    }

    public function test_tenant_isolation_prevents_cross_tenant_url_resolution(): void
    {
        $ownerTenant = (string) Str::uuid();
        $otherTenant = (string) Str::uuid();
        $identity = app(UrlIdentityService::class)->register(
            $ownerTenant,
            'product',
            'product-123',
            'Private Product',
        );

        $this->get(
            $identity->canonicalPath(),
            ['Host' => $this->registerTenantHost($otherTenant, 'other.test')],
        )->assertNotFound();
    }

    public function test_sitemap_contains_only_indexable_canonical_urls(): void
    {
        $tenantId = (string) Str::uuid();
        $service = app(UrlIdentityService::class);
        $indexable = $service->register(
            $tenantId,
            'product',
            'product-1',
            'Indexable Product',
            true,
        );
        $service->register(
            $tenantId,
            'product',
            'product-2',
            'No Index Product',
            false,
        );

        $response = $this->get(
            '/sitemap/product.xml',
            ['Host' => $this->registerTenantHost($tenantId)],
        );

        $response->assertOk()
            ->assertSee($indexable->canonicalPath(), false)
            ->assertDontSee('no-index-product', false);
    }

    public function test_sitemap_index_partitions_by_content_type(): void
    {
        $tenantId = (string) Str::uuid();
        $service = app(UrlIdentityService::class);
        $service->register($tenantId, 'product', 'product-1', 'Product');
        $service->register($tenantId, 'article', 'article-1', 'Article');

        $response = $this->get(
            '/sitemap.xml',
            ['Host' => $this->registerTenantHost($tenantId)],
        );

        $response->assertOk()
            ->assertSee('/sitemap/article.xml', false)
            ->assertSee('/sitemap/product.xml', false);
    }

    public function test_short_link_codes_are_unique_within_a_tenant(): void
    {
        $tenantId = (string) Str::uuid();
        $service = app(UrlIdentityService::class);
        $shortLinks = app(ShortLinkService::class);

        $first = $service->register($tenantId, 'page', 'page-1', 'First');
        $second = $service->register($tenantId, 'page', 'page-2', 'Second');

        $a = $shortLinks->create($tenantId, $first->id);
        $b = $shortLinks->create($tenantId, $second->id);

        self::assertNotSame($a->code, $b->code);
    }
}
