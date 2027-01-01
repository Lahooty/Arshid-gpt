<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class SiteDomainApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_domain_verification_token_is_never_returned_by_settings_api(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Domain Security Owner',
            'domain-security-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $this->seedDomain('private-verification-secret');

        $this->actingAs($owner)
            ->getJson('/api/v1/settings/site/domain')
            ->assertOk()
            ->assertJsonPath('domain.hostname', 'example.test')
            ->assertJsonPath('domain.verification_token_configured', true)
            ->assertJsonMissingPath('domain.verification_token')
            ->assertDontSee('private-verification-secret');
    }

    public function test_generic_site_settings_update_cannot_replace_domain_verification_token(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Domain Update Owner',
            'domain-update-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $this->seedDomain('server-managed-verification-secret');

        $this->actingAs($owner)
            ->patchJson('/api/v1/settings/site/domain', [
                'hostname' => 'updated.example.test',
                'verification_token' => 'attacker-controlled-value',
            ])
            ->assertOk()
            ->assertJsonPath('domain.hostname', 'updated.example.test')
            ->assertJsonPath('domain.verification_token_configured', true)
            ->assertJsonMissingPath('domain.verification_token')
            ->assertDontSee('server-managed-verification-secret')
            ->assertDontSee('attacker-controlled-value');

        self::assertSame(
            'server-managed-verification-secret',
            DB::table('site_domains')->where('id', 1)->value('verification_token'),
        );
    }

    private function seedDomain(string $verificationToken): void
    {
        DB::table('site_domains')->insert([
            'id' => 1,
            'hostname' => 'example.test',
            'is_primary' => true,
            'https_only' => true,
            'verification_method' => 'dns',
            'verification_token' => $verificationToken,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
