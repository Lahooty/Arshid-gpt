<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Settings\Application\Url\SiteUrlSettingsRepository;
use Modules\Settings\Domain\Url\UrlSettings;
use Modules\Url\Application\UrlIdentityService;
use Tests\TestCase;

final class TenantUrlTrailingSlashResolutionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Laravel's default test URL preparation uses UrlGenerator::to(), which
     * deliberately trims trailing slashes. That makes slash-canonicalization
     * requests impossible to exercise through get() unless the raw path is
     * preserved before Symfony creates the request.
     *
     * @param  string|\\Illuminate\\Support\\Uri  $uri
     */
    protected function prepareUrlForRequest($uri)
    {
        $uri = $uri instanceof \\Illuminate\\Support\\Uri ? $uri->value() : $uri;

        if (is_string($uri) && str_starts_with($uri, '/')) {
            return rtrim(url('/'), '/').$uri;
        }

        return parent::prepareUrlForRequest($uri);
    }

    public function test_url_resolution_redirects_to_installation_trailing_slash_canonical_path(): void
    {
        app(SiteUrlSettingsRepository::class)->save(UrlSettings::fromArray(['patterns' => ['page' => '/docs/{slug}'], 'trailing_slash_policy' => 'always']));
        $identity = app(UrlIdentityService::class)->synchronizePublishedContent('page-slash-1', 'slash-guide', 'Slash guide');
        $canonicalPath = $identity->canonicalPath();

        // Keep the trailing slash before the query string so the request URI is unambiguous.
        $response = $this->get($canonicalPath.'?__trailing_slash_test=1');
        $this->assertSame(
            200,
            $response->getStatusCode(),
            sprintf(
                'canonical=%s; location=%s; body=%s',
                $canonicalPath,
                (string) $response->headers->get('Location'),
                $response->getContent(),
            ),
        );
        $response->assertJsonPath('canonical_url', $canonicalPath);
        $this->get(rtrim($canonicalPath, '/'))->assertStatus(301)->assertRedirect($canonicalPath);
    }

    public function test_url_resolution_redirects_to_installation_without_trailing_slash_when_policy_is_never(): void
    {
        app(SiteUrlSettingsRepository::class)->save(UrlSettings::fromArray(['patterns' => ['page' => '/docs/{slug}'], 'trailing_slash_policy' => 'never']));
        $identity = app(UrlIdentityService::class)->synchronizePublishedContent('page-no-slash-1', 'slash-guide', 'Slash guide');
        $canonicalPath = $identity->canonicalPath();

        $response = $this->get($canonicalPath);
        $response->assertOk()->assertJsonPath('canonical_url', $canonicalPath);

        $this->get($canonicalPath.'/?__trailing_slash_test=1')
            ->assertStatus(301)
            ->assertRedirect($canonicalPath);
    }
}
