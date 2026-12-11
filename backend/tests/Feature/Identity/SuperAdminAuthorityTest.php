<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class SuperAdminAuthorityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_owner_can_assign_and_revoke_super_admin_authority(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'super-admin-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $member = User::factory()->create(['name' => 'Super Admin Candidate']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);

        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'catalog.product.price.update'));
        $this->actingAs($owner)->postJson('/api/v1/identity/super-admins/'.$member->id, [
            'reason' => 'Initial security administrator assignment',
        ])->assertCreated()->assertJsonPath('authority', 'super_admin');

        self::assertTrue($authorization->allows($tenantId, (int) $member->id, 'catalog.product.price.update'));
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'settings.site.type.change'));
        $this->assertDatabaseHas('identity_authority_audit_events', [
            'subject_user_id' => $member->id,
            'event_key' => 'super_admin.assigned',
        ]);

        $this->actingAs($owner)->deleteJson('/api/v1/identity/super-admins/'.$member->id, [
            'reason' => 'Assignment ended',
        ])->assertOk()->assertJsonPath('status', 'revoked');

        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'catalog.product.price.update'));
        $this->assertDatabaseHas('identity_authority_audit_events', [
            'subject_user_id' => $member->id,
            'event_key' => 'super_admin.revoked',
        ]);
    }

    public function test_group_code_alone_cannot_grant_super_admin_authority(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'super-admin-code-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $member = User::factory()->create(['name' => 'Code Only Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id.'/group', [
            'group_code' => '1010',
        ])->assertUnprocessable();

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'catalog.product.price.update'));
    }

    public function test_non_owner_cannot_assign_super_admin_authority(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'super-admin-denied-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $manager = User::factory()->create(['name' => 'Ordinary Manager']);
        $candidate = User::factory()->create(['name' => 'Candidate']);
        foreach ([$manager, $candidate] as $member) {
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $member->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->actingAs($manager)->postJson('/api/v1/identity/super-admins/'.$candidate->id)
            ->assertForbidden();
    }

    public function test_super_admin_listing_is_installation_wide_and_owner_only(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Listing Owner',
            'super-admin-list-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $memberA = User::factory()->create(['name' => 'First Super Admin']);
        $memberB = User::factory()->create(['name' => 'Second Super Admin']);

        $this->actingAs($owner)->postJson('/api/v1/identity/super-admins/'.$memberA->id)->assertCreated();
        $this->actingAs($owner)->postJson('/api/v1/identity/super-admins/'.$memberB->id)->assertCreated();

        $response = $this->actingAs($owner)->getJson('/api/v1/identity/super-admins')->assertOk();
        self::assertEqualsCanonicalizing(
            [(int) $memberA->id, (int) $memberB->id],
            array_map('intval', array_column($response->json('super_admins'), 'user_id')),
        );

        $ordinaryUser = User::factory()->create();
        $this->actingAs($ordinaryUser)->getJson('/api/v1/identity/super-admins')->assertForbidden();
    }
}
