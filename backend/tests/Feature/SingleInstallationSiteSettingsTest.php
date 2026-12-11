<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Settings\Application\Site\SiteDomainRepository;
use Modules\Settings\Application\Site\SiteIdentityRepository;
use Modules\Settings\Application\Site\SiteSeoRepository;
use Modules\Settings\Application\Site\SiteSitemapRepository;
use Modules\Settings\Domain\Site\SiteDomain;
use Modules\Settings\Domain\Site\SiteIdentity;
use Modules\Settings\Domain\Site\SiteSeo;
use Modules\Settings\Domain\Site\SiteSitemap;
use Tests\TestCase;

final class SingleInstallationSiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_settings_tables_have_no_tenant_column(): void
    {
        foreach ([
            'site_profiles',
            'site_countries',
            'site_settings',
            'site_identities',
            'site_domains',
            'site_seo',
            'site_sitemaps',
            'business_profiles',
            'site_measurement_unit_profiles',
            'url_settings',
        ] as $table) {
            self::assertTrue(Schema::hasTable($table), $table.' must exist.');
            self::assertFalse(Schema::hasColumn($table, 'tenant_id'), $table.' must be installation-wide.');
        }
    }

    public function test_domain_identity_seo_and_sitemap_persist_as_singleton_records(): void
    {
        $domains = app(SiteDomainRepository::class);
        $identities = app(SiteIdentityRepository::class);
        $seo = app(SiteSeoRepository::class);
        $sitemap = app(SiteSitemapRepository::class);

        $domains->save(new SiteDomain('arshida.example'));
        $identities->save(new SiteIdentity(name: 'Arshida', title: 'Arshida CMS'));
        $seo->save(new SiteSeo('Arshida'));
        $sitemap->save(new SiteSitemap(enabled: true));

        self::assertSame('arshida.example', $domains->get()->hostname);
        self::assertSame('Arshida', $identities->get()->name);
        self::assertSame('Arshida', $seo->get()->defaultTitle);
        self::assertTrue($sitemap->get()->enabled);

        foreach (['site_domains', 'site_identities', 'site_seo', 'site_sitemaps'] as $table) {
            self::assertSame(1, DB::table($table)->count(), $table.' must contain one installation record.');
            self::assertSame(1, (int) DB::table($table)->value('id'));
        }
    }
}
