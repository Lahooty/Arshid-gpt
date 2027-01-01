<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SiteDomainRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteDomain;
use Tests\TestCase;

final class SiteDomainApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_domain_verification_token_is_never_returned_or_client_writable(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Domain Owner',
            'domain-security-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        app(SiteDomainRepository::class)->save(new SiteDomain(
            hostname: 'initial.example',
            verificationMethod: 'dns',
            verificationToken: 'server-managed-secret',
        ));

        $this->actingAs($owner)
            ->getJson('/api/v1/settings/site/domain')
            ->assertOk()
            ->assertJsonPath('domain.hostname', 'initial.example')
            ->assertJsonPath('domain.verification_method', 'dns')
            ->assertJsonPath('domain.verification_token_configured', true)
            ->assertJsonMissingPath('domain.verification_token');

        $this->actingAs($owner)
            ->patchJson('/api/v1/settings/site/domain', [
                'hostname' => 'updated.example',
                'verification_token' => 'attacker-controlled-value',
            ])
            ->assertOk()
            ->assertJsonPath('domain.hostname', 'updated.example')
            ->assertJsonPath('domain.verification_token_configured', true)
            ->assertJsonMissingPath('domain.verification_token');

        self::assertSame(
            'server-managed-secret',
            DB::table('site_domains')->where('id', 1)->value('verification_token'),
        );
    }
}
