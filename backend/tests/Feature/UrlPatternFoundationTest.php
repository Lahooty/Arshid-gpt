<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Url\Application\UrlIdentityService;
use Modules\Url\Domain\Url\Slug;
use Tests\TestCase;

final class UrlPatternFoundationTest extends TestCase
{
    use RefreshDatabase;

    private function registerTenantHost(string $tenantId): void
    {
        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => 'site.test',
            'is_primary' => true,
            'https_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withServerVariables(['HTTP_HOST' => 'site.test']);
    }

    public function test_custom_pattern_supports_time_brand_warehouse_and_manual_components(): void
    {
        $tenantId = (string) Str::uuid();

        $identity = app(UrlIdentityService::class)->register(
            $tenantId,
            'product',
            'product-900',
            'Blue Catheter',
            true,
            urlPattern: '/{prefix}/{year}/{month}/{day}/{brand}/{warehouse}/{floor}/{row}/{custom_code}/{slug}/{public_id}',
            components: [
                'prefix' => 'pdr',
                'brand' => 'PolyMed',
                'warehouse' => 'Central',
                'floor' => '2',
                'row' => 'A-03',
                'custom_code' => 'IC-Blue-01',
            ],
        );

        self::assertSame(
            '/pdr/'.$identity->lastModifiedAt?->format('Y').'/'.$identity->lastModifiedAt?->format('m').'/'.$identity->lastModifiedAt?->format('d').'/polymed/central/2/a-03/ic-blue-01/blue-catheter/'.$identity->publicId,
            $identity->canonicalPath(),
        );
    }

    public function test_pattern_can_be_changed_and_old_url_is_preserved_by_301(): void
    {
        $tenantId = (string) Str::uuid();
        $service = app(UrlIdentityService::class);

        $identity = $service->register(
            $tenantId,
            'service',
            'service-1',
            'Repair Service',
            urlPattern: '/{prefix}/{slug}/{public_id}',
            components: ['prefix' => 'srv'],
        );

        $oldPath = $identity->canonicalPath();

        $updated = $service->changePattern(
            $tenantId,
            $identity->id,
            '/{prefix}/{brand}/{slug}/{public_id}',
            ['prefix' => 'srv', 'brand' => 'brand-a'],
        );

        self::assertNotSame($oldPath, $updated->canonicalPath());

        $this->registerTenantHost($tenantId);
        $this->get($oldPath)
            ->assertStatus(301)
            ->assertRedirect($updated->canonicalPath());
    }

    public function test_custom_pattern_resolves_through_generic_url_route(): void
    {
        $tenantId = (string) Str::uuid();
        $identity = app(UrlIdentityService::class)->register(
            $tenantId,
            'service',
            'service-2',
            'Emergency Service',
            urlPattern: '/{prefix}/{hour}/{minute}/{slug}/{public_id}',
            components: ['prefix' => 'srv'],
        );

        $this->registerTenantHost($tenantId);
        $this->get($identity->canonicalPath())
            ->assertOk()
            ->assertJsonPath('canonical_url', $identity->canonicalPath());
    }

    public function test_pattern_requires_immutable_public_id(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(UrlIdentityService::class)->register(
            (string) Str::uuid(),
            'product',
            'product-3',
            'Invalid',
            urlPattern: '/{prefix}/{slug}',
            components: ['prefix' => 'pdr'],
        );
    }

    public function test_persian_slug_preserves_unicode_and_normalizes_common_arabic_variants(): void
    {
        self::assertSame(
            'انژیوکت-آبی-پلیمد-۱۲۳',
            Slug::fromString('انژیوکت آبی پلیمد ۱۲۳')->value,
        );

        self::assertSame(
            'کالا-یی-ویژه',
            Slug::fromString('كالا يي ويژه')->value,
        );
    }

    public function test_persian_slug_and_utf8_pattern_render_without_corruption(): void
    {
        $tenantId = (string) Str::uuid();

        $identity = app(UrlIdentityService::class)->register(
            $tenantId,
            'product',
            'product-persian',
            'انژیوکت آبی پلیمد',
            true,
            urlPattern: '/{prefix}/{brand}/{slug}/{public_id}',
            components: [
                'prefix' => 'محصول',
                'brand' => 'پلیمد',
            ],
        );

        self::assertSame(
            'محصول',
            rawurldecode(explode('/', trim($identity->canonicalPath(), '/'))[0]),
        );
        self::assertStringContainsString('پلیمد', $identity->canonicalPath());
        self::assertStringContainsString('انژیوکت-آبی-پلیمد', $identity->canonicalPath());
        self::assertTrue(mb_check_encoding($identity->canonicalPath(), 'UTF-8'));
    }
}
