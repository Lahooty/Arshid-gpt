<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReconcileSiteTypeDowngrade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Application\User\SidGenerator;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class SiteTypeChangeWarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_switching_to_commerce_requires_confirmation_and_runs_through_migration(): void
    {
        Queue::fake();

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
            'confirm_group_migration' => true,
        ])->assertStatus(202)->assertJsonPath('status', 'running');

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'personal']);

        $migrationId = (int) DB::table('identity_site_type_migrations')
            ->where('tenant_id', $tenantId)
            ->value('id');
        (new ReconcileSiteTypeDowngrade($migrationId))->handle(
            app(SiteTypeGroupPolicy::class),
            app(SidGenerator::class),
            app(SiteProfileRepository::class),
        );

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'commerce']);
        $this->assertDatabaseHas('identity_site_type_migrations', ['id' => $migrationId, 'status' => 'completed']);
    }

    public function test_switching_away_from_commerce_warns_that_data_is_retained(): void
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
            ->assertJsonPath('warning.code', 'commerce_capabilities_disabled')
            ->assertJsonPath('warning.irreversible', false)
            ->assertJsonPath('warning.confirmation_field', 'confirm_site_type_change');

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'commerce']);

        $this->patchJson('/api/v1/settings/site', [
            'site_type' => 'corporate',
            'confirm_site_type_change' => true,
            'confirm_group_migration' => true,
        ])->assertStatus(202)->assertJsonPath('status', 'running');

        self::assertDatabaseHas('tenant_site_profiles', ['tenant_id' => $tenantId, 'site_type' => 'commerce']);
        Queue::assertPushed(ReconcileSiteTypeDowngrade::class);
    }
}
