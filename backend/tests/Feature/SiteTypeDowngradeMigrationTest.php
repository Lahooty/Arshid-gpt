<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReconcileSiteTypeDowngrade;
use App\Models\User;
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

final class SiteTypeDowngradeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_confirmation_queues_downgrade_and_blocks_site_until_completion(): void
    {
        Queue::fake();
        $owner = app(BootstrapOwner::class)->execute('Education Owner', 'education-owner@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::EDUCATION);
        $member = User::factory()->create(['group_code' => '1250']);
        $manager = User::factory()->create(['group_code' => '1090']);
        $inactiveMember = User::factory()->create(['group_code' => '1250']);
        foreach ([$member, $manager] as $siteMember) {
            DB::table('identity_memberships')->insert(['tenant_id' => $tenantId, 'user_id' => $siteMember->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $inactiveMember->id,
            'status' => 'inactive',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($owner)->patchJson('/api/v1/settings/site', ['site_type' => 'personal', 'confirm_group_migration' => true])
            ->assertStatus(202)->assertJsonPath('status', 'running');

        $this->actingAs($owner)->patchJson('/api/v1/settings/site', ['site_type' => 'personal', 'confirm_group_migration' => true])
            ->assertStatus(409);
        self::assertSame(1, DB::table('identity_site_type_migrations')->where('tenant_id', $tenantId)->count());
        Queue::assertPushed(ReconcileSiteTypeDowngrade::class, 1);

        self::assertSame(SiteType::EDUCATION, app(SelectSiteType::class)->current($tenantId)->siteType);
        Queue::assertPushed(ReconcileSiteTypeDowngrade::class);
        $this->getJson('/api/v1/user')->assertStatus(503)->assertJsonPath('error.code', 'SITE_TYPE_MIGRATION_IN_PROGRESS');
        $this->getJson('/api/v1/settings/site-type-migration')->assertOk()->assertJsonPath('migration.status', 'running');

        $migrationId = (int) DB::table('identity_site_type_migrations')->where('tenant_id', $tenantId)->value('id');
        (new ReconcileSiteTypeDowngrade($migrationId))->handle(
            app(SiteTypeGroupPolicy::class),
            app(SidGenerator::class),
            app(SiteProfileRepository::class),
        );

        $member->refresh();
        $manager->refresh();
        self::assertSame('1300', $member->group_code);
        self::assertSame('1190', $manager->group_code);
        $inactiveMember->refresh();
        self::assertSame('1300', $inactiveMember->group_code);
        self::assertSame(SiteType::PERSONAL, app(SelectSiteType::class)->current($tenantId)->siteType);
        self::assertDatabaseHas('identity_site_type_migrations', ['id' => $migrationId, 'status' => 'completed']);
        $this->getJson('/api/v1/user')->assertOk();
    }

    public function test_downgrade_requires_explicit_owner_confirmation(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Education Owner Two', 'education-owner-two@example.com', 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        $tenantId = (string) $account->tenant_id;
        app(SelectSiteType::class)->execute($tenantId, SiteType::EDUCATION);
        $this->actingAs($owner)->patchJson('/api/v1/settings/site', ['site_type' => 'personal'])
            ->assertStatus(409)->assertJsonPath('error.code', 'SITE_TYPE_GROUP_MIGRATION_CONFIRMATION_REQUIRED');
        self::assertDatabaseMissing('identity_site_type_migrations', ['tenant_id' => $tenantId]);
    }
}
