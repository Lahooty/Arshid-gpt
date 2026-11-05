<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Settings\Application\Url\TenantUrlSettingsRepository;
use Modules\Settings\Domain\Url\UrlSettings;
use Modules\Url\Application\UrlIdentityService;
use Tests\TestCase;

final class TenantUrlTrailingSlashResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_url_resolution_redirects_to_tenant_trailing_slash_canonical_path(): void
    {
        $tenantId = (string) Str::uuid();
        app(TenantUrlSettingsRepository::class)->save($tenantId, UrlSettings::fromArray([
            'patterns' => ['page' => '/docs/{slug}'],
            'trailing_slash_policy' => 'always',
        ]));

        $identity = app(UrlIdentityService::class)->synchronizePublishedContent(
            $tenantId,
            'page-slash-1',
            'slash-guide',
            'Slash guide',
        );
        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => 'slash.test',
            'is_primary' => true,
            'https_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $canonicalPath = $identity->canonicalPath();
        $withoutSlash = rtrim($canonicalPath, '/');

        $this->call('GET', $withoutSlash, [], [], [], [
            'HTTP_HOST' => 'slash.test',
            'REQUEST_URI' => $withoutSlash,
        ])->assertStatus(301)->assertRedirect($canonicalPath);
        $this->call('GET', $canonicalPath, [], [], [], [
            'HTTP_HOST' => 'slash.test',
            'REQUEST_URI' => $canonicalPath,
        ])->assertOk()->assertJsonPath('canonical_url', $canonicalPath);
    }
}
