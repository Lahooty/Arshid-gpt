<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Jobs\ReconcileSiteTypeDowngrade;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Application\User\SidGenerator;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class SiteTypeMigrationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_resume_a_failed_migration_from_its_checkpoint_idempotently(): void
    {
        Queue::fake();

        $owner = app(BootstrapOwner::class)->execute(
            'Migration Recovery Owner',
            'migration-recovery-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')
            ->where('owner_user_id', $owner->id)
            ->value('tenant_id');
        app(SelectSiteType::class)->execute($tenantId, SiteType::EDUCATION);

        $member = User::factory()->create(['group_code' => '1290']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'inactive',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migrationId = DB::table('identity_site_type_migrations')->insertGetId([
            'tenant_id' => $tenantId,
            'from_type' => 'education',
            'target_type' => 'personal',
            'status' => 'failed',
            'active_lock' => null,
            'requested_by_user_id' => $owner->id,
            'approved_by_user_id' => $owner->id,
            'last_user_id' => $owner->id,
            'total_members' => 2,
            'processed_members' => 1,
            'started_at' => now()->subMinute(),
            'failed_at' => now(),
            'failure_reason' => 'Simulated interruption after the owner checkpoint.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)
            ->postJson('/api/v1/settings/site-type-migration/retry')
            ->assertAccepted()
            ->assertJsonPath('migration_id', $migrationId)
            ->assertJsonPath('status', 'running');

        $this->assertDatabaseHas('identity_site_type_migrations', [
            'id' => $migrationId,
            'status' => 'running',
            'active_lock' => $tenantId,
            'failed_at' => null,
        ]);
        Queue::assertPushed(ReconcileSiteTypeDowngrade::class, 1);

        $job = new ReconcileSiteTypeDowngrade($migrationId);
        $job->handle(
            app(SiteTypeGroupPolicy::class),
            app(SidGenerator::class),
            app(SiteProfileRepository::class),
        );

        $this->assertDatabaseHas('identity_site_type_migrations', [
            'id' => $migrationId,
            'status' => 'completed',
            'processed_members' => 2,
            'total_members' => 2,
        ]);
        self::assertSame('1300', $member->fresh()->group_code);
        self::assertSame(SiteType::PERSONAL, app(SelectSiteType::class)->current($tenantId)?->siteType);

        $job->handle(
            app(SiteTypeGroupPolicy::class),
            app(SidGenerator::class),
            app(SiteProfileRepository::class),
        );
        $this->assertDatabaseHas('identity_site_type_migrations', [
            'id' => $migrationId,
            'status' => 'completed',
            'processed_members' => 2,
        ]);

        $this->actingAs($owner)
            ->postJson('/api/v1/settings/site-type-migration/retry')
            ->assertNotFound();
    }

    public function test_non_owner_cannot_inspect_or_retry_site_type_migrations(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Migration Owner',
            'migration-owner-security@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')
            ->where('owner_user_id', $owner->id)
            ->value('tenant_id');

        $member = User::factory()->create(['name' => 'Ordinary Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->getJson('/api/v1/settings/site-type-migration')
            ->assertForbidden();

        $this->actingAs($member)
            ->postJson('/api/v1/settings/site-type-migration/retry')
            ->assertForbidden();

        $this->assertDatabaseMissing('identity_site_type_migrations', [
            'tenant_id' => $tenantId,
        ]);
    }
}
