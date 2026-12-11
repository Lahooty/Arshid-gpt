<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Modules\\Settings\\Application\\Url\\TenantUrlSettingsRepository;
use Modules\\Settings\\Domain\\Url\\UrlSettings;
use Modules\\Url\\Application\\UrlIdentityService;
use Tests\\TestCase;

final class ContentUrlFormattingPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_installation_can_preserve_slug_case_and_require_trailing_slash(): void
    {
        app(TenantUrlSettingsRepository::class)->save(UrlSettings::fromArray(['patterns' => ['page' => '/docs/{slug}'], 'trailing_slash_policy' => 'always', 'lowercase_slugs' => false]));
        $identity = app(UrlIdentityService::class)->synchronizePublishedContent('page-301', 'Getting-Started', 'Getting Started');
        self::assertSame('/docs/Getting-Started/'.$identity->publicId.'/', $identity->canonicalPath());
    }

    public function test_default_lowercase_and_no_trailing_slash_policy_remain_supported(): void
    {
        $identity = app(UrlIdentityService::class)->synchronizePublishedContent('page-302', 'Getting-Started', 'Getting Started');
        self::assertSame('/getting-started/'.$identity->publicId, $identity->canonicalPath());
    }
}
