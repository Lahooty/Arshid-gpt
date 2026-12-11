<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Modules\\Settings\\Application\\Url\\TenantUrlSettingsRepository;
use Modules\\Settings\\Domain\\Url\\UrlSettings;
use Modules\\Url\\Application\\UrlIdentityService;
use Tests\\TestCase;

final class ContentUrlLifecyclePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_url_sync_uses_installation_page_pattern(): void
    {
        app(TenantUrlSettingsRepository::class)->save(UrlSettings::fromArray(['patterns' => ['page' => '/docs/{slug}']]));
        $identity = app(UrlIdentityService::class)->synchronizePublishedContent('page-100', 'getting-started', 'Getting started');
        self::assertSame('/docs/getting-started/'.$identity->publicId, $identity->canonicalPath());
    }

    public function test_installation_can_disable_redirect_creation_on_slug_change(): void
    {
        app(TenantUrlSettingsRepository::class)->save(UrlSettings::fromArray(['patterns' => ['page' => '/docs/{slug}'], 'redirect_on_slug_change' => false]));
        $service = app(UrlIdentityService::class);
        $identity = $service->synchronizePublishedContent('page-101', 'first-title', 'First title');
        $service->synchronizePublishedContent('page-101', 'second-title', 'Second title');
        self::assertDatabaseMissing('url_redirects', ['source_path' => $identity->canonicalPath()]);
    }

    public function test_deleted_content_creates_an_installation_wide_idempotent_url_tombstone(): void
    {
        $service = app(UrlIdentityService::class);
        $service->deleteContent('page-102');
        $service->deleteContent('page-102');
        self::assertSame(1, DB::table('url_content_tombstones')->where('content_type', 'page')->where('content_id', 'page-102')->count());
    }
}
