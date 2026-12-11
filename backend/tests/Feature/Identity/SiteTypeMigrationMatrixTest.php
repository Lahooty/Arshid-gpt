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
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class SiteTypeMigrationMatrixTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_thirty_directed_site_type_migrations_reconcile_direct_user_authorization(): void
    {
        Queue::fake();
        $policy = app(SiteTypeGroupPolicy::class);
        $paths = $policy->migrationPaths();
        self::assertCount(30, $paths);

        $owner = app(BootstrapOwner::class)->execute(
            'Migration Matrix Owner',
            'migration-matrix-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $installationContext = '';
        $legacyContext = 'installation';

        foreach ($paths as $index => $path) {
            $source = SiteType::from($path['from']);
            $target = SiteType::from($path['to']);
            app(SelectSiteType::class)->execute($installationContext, $source);

            $sourceGroup = match ($source) {
                SiteType::COMMERCE, SiteType::SERVICE => GroupCode::SALES->value,
                SiteType::EDUCATION => GroupCode::CLASS_MANAGER->value,
                default => GroupCode::SITE_MEMBER->value,
            };
            $member = User::factory()->create(['group_code' => $sourceGroup]);
            $membershipId = DB::table('identity_memberships')->insertGetId([
                'tenant_id' => $legacyContext,
                'user_id' => $member->id,
                'status' => $index % 2 === 0 ? 'active' : 'inactive',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $permissionId = DB::table('identity_permissions')->where('key', 'settings.site.view')->value('id');
            self::assertNotNull($permissionId);
            DB::table('identity_user_permission_overrides')->insert([
                'tenant_id' => $legacyContext,
                'user_id' => $member->id,
                'permission_id' => $permissionId,
                'effect' => 'allow',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $responsibilityId = DB::table('identity_responsibilities')->insertGetId([
                'tenant_id' => $legacyContext,
                'code' => 'migration-matrix-'.$index,
                'name' => 'Migration Matrix Responsibility '.$index,
                'origin' => 'custom',
                'status' => 'active',
                'created_by_user_id' => $owner->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('identity_user_responsibilities')->insert([
                'user_id' => $member->id,
                'responsibility_id' => $responsibilityId,
                'status' => 'active',
                'assigned_by_user_id' => $owner->id,
                'approved_by_user_id' => $owner->id,
                'assigned_at' => now(),
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $roleId = DB::table('identity_roles')->insertGetId([
                'tenant_id' => $legacyContext,
                'name' => 'Migration Matrix Role '.$index,
                'code' => 'migration_matrix_role_'.$index,
                'role_class' => 'standard',
                'level' => 10,
                'is_system' => false,
                'grants_all_permissions' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $groupId = DB::table('identity_groups')->insertGetId([
                'tenant_id' => $legacyContext,
                'name' => 'Migration Matrix Group '.$index,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('identity_group_roles')->insert([
                'group_id' => $groupId,
                'role_id' => $roleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('identity_user_groups')->insert([
                'membership_id' => $membershipId,
                'user_id' => $member->id,
                'group_id' => $groupId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->actingAs($owner)->patchJson('/api/v1/settings/site', [
                'site_type' => $target->value,
                'confirm_site_type_change' => true,
                'confirm_group_migration' => true,
            ])->assertStatus(202)
                ->assertJsonPath('current_site_type', $source->value)
                ->assertJsonPath('target_site_type', $target->value);

            $migrationId = (int) DB::table('identity_site_type_migrations')->orderByDesc('id')->value('id');
            $totalUsers = DB::table('users')->count();
            self::assertSame($source, app(SelectSiteType::class)->current($installationContext)->siteType);

            (new ReconcileSiteTypeDowngrade($migrationId))->handle(
                $policy,
                app(SidGenerator::class),
                app(SiteProfileRepository::class),
            );

            $expectedGroup = in_array($sourceGroup, $policy->availableGroupCodes($target->value), true)
                ? $sourceGroup
                : GroupCode::SITE_MEMBER->value;

            self::assertSame($target, app(SelectSiteType::class)->current($installationContext)->siteType);
            self::assertSame($expectedGroup, $member->fresh()->group_code);
            $this->assertDatabaseHas('identity_site_type_migrations', [
                'id' => $migrationId,
                'status' => 'completed',
                'processed_members' => $totalUsers,
                'total_members' => $totalUsers,
            ]);

            if ($expectedGroup !== $sourceGroup) {
                $this->assertDatabaseMissing('identity_user_permission_overrides', [
                    'user_id' => $member->id,
                    'permission_id' => $permissionId,
                ]);
                $this->assertDatabaseHas('identity_user_responsibilities', [
                    'user_id' => $member->id,
                    'responsibility_id' => $responsibilityId,
                    'status' => 'revoked',
                ]);
                $this->assertDatabaseMissing('identity_user_groups', [
                    'user_id' => $member->id,
                    'group_id' => $groupId,
                ]);
            } else {
                $this->assertDatabaseHas('identity_user_permission_overrides', [
                    'user_id' => $member->id,
                    'permission_id' => $permissionId,
                ]);
                $this->assertDatabaseHas('identity_user_responsibilities', [
                    'user_id' => $member->id,
                    'responsibility_id' => $responsibilityId,
                    'status' => 'active',
                ]);
                $this->assertDatabaseHas('identity_user_groups', [
                    'user_id' => $member->id,
                    'group_id' => $groupId,
                ]);
            }
        }

        self::assertSame(30, DB::table('identity_site_type_migrations')->where('status', 'completed')->count());
    }
}
