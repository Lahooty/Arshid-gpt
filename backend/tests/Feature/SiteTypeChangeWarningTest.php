<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReconcileSiteTypeDowngrade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class SiteTypeChangeWarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_switching_to_commerce_requires_confirmation_and_returns_cost_warning(): void
    {
        $user = app(BootstrapOwner::class)->execute(
            'Site Owner',
            'site-owner@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $this->actingAs($user);

        $account = app(CurrentAccount::class)->forUser((int) $user->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        $siteTypes = app(SelectSiteType::class);
        $siteTypes->execute($tenantId, SiteType::PERSONAL);

        $this->patchJson('/api/v1/settings/site', ['site_type' => 'commerce'])
            ->assertStatus(409)
            ->assertJsonPath('warning.code', 'commerce_activation')
            ->assertJsonPath('warning.confirmation_field', 'confirm_site_type_change');

        self::assertSame(SiteType::PERSONAL, $siteTypes->current($tenantId)->siteType);

        $this->patchJson('/api/v1/settings/site', [
            'site_type' => 'commerce',
            'confirm_site_type_change' => true,
        ])->assertOk();

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'commerce']);
    }

    public function test_switching_away_from_commerce_requires_irreversible_deletion_confirmation(): void
    {
        Queue::fake();

        $user = app(BootstrapOwner::class)->execute(
            'Store Owner',
            'store-owner@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $this->actingAs($user);

        $account = app(CurrentAccount::class)->forUser((int) $user->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        $siteTypes = app(SelectSiteType::class);
        $siteTypes->execute($tenantId, SiteType::COMMERCE);

        $this->patchJson('/api/v1/settings/site', ['site_type' => 'corporate'])
            ->assertStatus(409)
            ->assertJsonPath('warning.code', 'commerce_data_deletion')
            ->assertJsonPath('warning.irreversible', true)
            ->assertJsonPath('warning.confirmation_field', 'confirm_irreversible_deletion');

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'commerce']);

        $this->patchJson('/api/v1/settings/site', [
            'site_type' => 'corporate',
            'confirm_irreversible_deletion' => true,
            'confirm_group_migration' => true,
        ])->assertStatus(202)->assertJsonPath('status', 'running');

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'commerce']);
        Queue::assertPushed(ReconcileSiteTypeDowngrade::class);
    }
}
