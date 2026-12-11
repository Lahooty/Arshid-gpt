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
        $member = User::factory()->create(['name' => 'Super Admin Candidate']);

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);

        self::assertFalse($authorization->allows((int) $member->id, 'catalog.product.price.update'));
        $this->actingAs($owner)->postJson('/api/v1/identity/super-admins/'.$member->id, [
            'reason' => 'Initial security administrator assignment',
        ])->assertCreated()->assertJsonPath('authority', 'super_admin');

        self::assertTrue($authorization->allows((int) $member->id, 'catalog.product.price.update'));
        self::assertFalse($authorization->allows((int) $member->id, 'settings.site.type.change'));
        $this->assertDatabaseHas('identity_authority_audit_events', [
            'subject_user_id' => $member->id,
            'event_key' => 'super_admin.assigned',
        ]);

        $this->actingAs($owner)->deleteJson('/api/v1/identity/super-admins/'.$member->id, [
            'reason' => 'Assignment ended',
        ])->assertOk()->assertJsonPath('status', 'revoked');

        self::assertFalse($authorization->allows((int) $member->id, 'catalog.product.price.update'));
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
        $member = User::factory()->create(['name' => 'Code Only Member']);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$member->id.'/group', [
            'group_code' => '1010',
        ])->assertUnprocessable();

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertFalse($authorization->allows((int) $member->id, 'catalog.product.price.update'));
    }

    public function test_non_owner_cannot_assign_super_admin_authority(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Owner',
            'super-admin-denied-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $manager = User::factory()->create(['name' => 'Ordinary Manager']);
        $candidate = User::factory()->create(['name' => 'Candidate']);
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
    public function test_super_admin_can_use_delegated_role_and_group_permissions_but_not_owner_only_controls(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Delegating Owner',
            'super-admin-delegated-owner@example.test',
            'StrongPass9!',
            SiteCountryCode::AZ,
        );
        $superAdmin = User::factory()->create(['name' => 'Delegated Super Admin', 'status' => 'active']);
        $member = User::factory()->create(['name' => 'Group Member', 'status' => 'active']);

        $this->actingAs($owner)->postJson('/api/v1/identity/super-admins/'.$superAdmin->id)->assertCreated();

        $this->actingAs($superAdmin)->getJson('/api/v1/identity/roles')->assertOk();
        $role = $this->postJson('/api/v1/identity/roles', [
            'name' => 'Super Admin Managed Role',
            'permissions' => [],
        ])->assertCreated();

        $group = $this->postJson('/api/v1/identity/groups', [
            'name' => 'Super Admin Managed Group',
            'role_ids' => [(int) $role->json('id')],
        ])->assertCreated();

        $this->getJson('/api/v1/identity/groups')->assertOk();
        $this->postJson('/api/v1/identity/groups/'.$group->json('id').'/members', [
            'user_id' => (int) $member->id,
        ])->assertOk();

        $this->putJson('/api/v1/identity/permissions/owner-only/'.$member->id, ['enabled' => true])
            ->assertForbidden();

        $this->assertDatabaseHas('identity_user_groups', [
            'user_id' => $member->id,
            'group_id' => $group->json('id'),
        ]);
    }

}
