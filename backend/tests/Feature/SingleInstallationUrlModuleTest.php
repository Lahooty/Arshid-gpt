<?php

declare(strict_types=1);

namespace Tests\\Feature;

use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Schema;
use Modules\\Url\\Application\\UrlIdentityService;
use Tests\\TestCase;

final class SingleInstallationUrlModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_url_storage_has_no_tenant_partition_columns(): void
    {
        foreach (['url_identities', 'url_redirects', 'short_links', 'url_content_tombstones', 'url_settings'] as $table) {
            self::assertFalse(Schema::hasColumn($table, 'tenant_id'), $table.' must be installation-local.');
        }
    }

    public function test_url_identity_lifecycle_uses_installation_wide_repository_contract(): void
    {
        $service = app(UrlIdentityService::class);
        $identity = $service->synchronizePublishedContent('single-site-page-1', 'single-site', 'Single site');
        self::assertDatabaseHas('url_identities', ['id' => $identity->id, 'canonical_path' => $identity->canonicalPath()]);
        $service->deleteContent('single-site-page-1');
        self::assertDatabaseHas('url_content_tombstones', ['content_type' => 'page', 'content_id' => 'single-site-page-1']);
    }
}
