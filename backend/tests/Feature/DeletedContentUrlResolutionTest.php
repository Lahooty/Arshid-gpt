<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Url\Application\UrlIdentityService;
use Tests\TestCase;

final class DeletedContentUrlResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleted_content_url_returns_gone_instead_of_serving_stale_identity(): void
    {
        $tenantId = (string) Str::uuid();
        $identity = app(UrlIdentityService::class)->synchronizePublishedContent(
            $tenantId,
            'page-410',
            'removed-page',
            'Removed page',
        );

        DB::table('tenant_site_domains')->insert([
            'tenant_id' => $tenantId,
            'hostname' => 'gone.test',
            'is_primary' => true,
            'https_only' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        app(UrlIdentityService::class)->deleteContent($tenantId, 'page-410');

        $this->get('http://gone.test'.$identity->canonicalPath())->assertStatus(410);
    }
}
