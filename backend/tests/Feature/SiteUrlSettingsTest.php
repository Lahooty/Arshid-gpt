<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Settings\Application\Url\TenantUrlSettingsRepository;
use Modules\Settings\Domain\Url\UrlPatternKey;
use Modules\Settings\Domain\Url\UrlSettings;
use Tests\TestCase;

final class SiteUrlSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_define_homepage_blog_and_store_url_patterns(): void
    {
        $settings = app(TenantUrlSettingsRepository::class)->get((string) Str::uuid());

        self::assertSame('/', $settings->homepagePath);
        self::assertSame('/blog', $settings->patterns[UrlPatternKey::BLOG->value]);
        self::assertSame('/blog/category/{slug}', $settings->patterns[UrlPatternKey::BLOG_CATEGORY->value]);
        self::assertSame('/shop', $settings->patterns[UrlPatternKey::SHOP->value]);
        self::assertSame('/shop/brand/{slug}', $settings->patterns[UrlPatternKey::PRODUCT_BRAND->value]);
    }

    public function test_unknown_placeholder_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new UrlSettings('/', [UrlPatternKey::PAGE->value => '/pages/{id}']);
    }

    public function test_patterns_round_trip_through_tenant_repository(): void
    {
        $tenantId = (string) Str::uuid();
        $urls = app(TenantUrlSettingsRepository::class);

        $urls->save($tenantId, UrlSettings::fromArray([
            'homepage_path' => '/',
            'patterns' => [
                UrlPatternKey::BLOG->value => '/mag',
                UrlPatternKey::BLOG_POST->value => '/mag/{slug}',
            ],
            'trailing_slash_policy' => 'always',
            'lowercase_slugs' => false,
            'redirect_on_slug_change' => false,
        ]));

        $settings = $urls->get($tenantId);

        self::assertSame('/mag', $settings->patterns[UrlPatternKey::BLOG->value]);
        self::assertSame('/mag/{slug}', $settings->patterns[UrlPatternKey::BLOG_POST->value]);
        self::assertSame('always', $settings->trailingSlashPolicy);
        self::assertFalse($settings->lowercaseSlugs);
        self::assertFalse($settings->redirectOnSlugChange);
    }
}

