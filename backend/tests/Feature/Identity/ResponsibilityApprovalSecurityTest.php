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

final class ResponsibilityApprovalSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignment_requester_cannot_approve_their_own_assignment_even_with_approval_permission(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'approval-separation-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $manager = $this->createMember($tenantId, 'Requester');
        $subject = $this->createMember($tenantId, 'Subject');
        $this->allowPermissions($tenantId, (int) $manager->id, [
            'identity.responsibilities.assign',
            'identity.responsibilities.approve',
        ]);

        $responsibilityId = $this->createResponsibility($owner, 'approval-separation');
        $assignmentId = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$subject->id.'/responsibilities', [
            'responsibility_id' => $responsibilityId,
        ])->assertAccepted()->assertJsonPath('assignment.status', 'pending')->json('assignment.id');

        $this->actingAs($manager)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/approve')
            ->assertForbidden();
        $this->actingAs($manager)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/reject')
            ->assertForbidden();

        $this->assertDatabaseHas('identity_membership_responsibilities', [
            'id' => $assignmentId,
            'status' => 'pending',
            'approved_by_user_id' => null,
        ]);

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/approve')
            ->assertOk()->assertJsonPath('assignment.status', 'active');
    }

    public function test_pending_assignment_cannot_be_approved_after_subject_membership_becomes_inactive(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'inactive-subject-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $manager = $this->createMember($tenantId, 'Requester');
        $subject = $this->createMember($tenantId, 'Subject');
        $this->allowPermissions($tenantId, (int) $manager->id, ['identity.responsibilities.assign']);

        $responsibilityId = $this->createResponsibility($owner, 'inactive-subject');
        $assignmentId = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$subject->id.'/responsibilities', [
            'responsibility_id' => $responsibilityId,
        ])->assertAccepted()->json('assignment.id');

        DB::table('identity_memberships')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $subject->id)
            ->update(['status' => 'inactive', 'updated_at' => now()]);

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/approve')
            ->assertStatus(409);

        $this->assertDatabaseHas('identity_membership_responsibilities', [
            'id' => $assignmentId,
            'status' => 'pending',
            'approved_by_user_id' => null,
        ]);
    }

    public function test_assignment_from_another_account_cannot_be_approved(): void
    {
        $ownerA = app(BootstrapOwner::class)->execute('Owner A', 'cross-account-owner-a@example.test', 'password', SiteCountryCode::AZ);
        $ownerB = app(BootstrapOwner::class)->execute('Owner B', 'cross-account-owner-b@example.test', 'password', SiteCountryCode::AZ);
        $tenantA = (string) DB::table('accounts')->where('owner_user_id', $ownerA->id)->value('tenant_id');
        $tenantB = (string) DB::table('accounts')->where('owner_user_id', $ownerB->id)->value('tenant_id');

        $managerB = $this->createMember($tenantB, 'Account B requester');
        $subjectB = $this->createMember($tenantB, 'Account B subject');
        $this->allowPermissions($tenantB, (int) $managerB->id, ['identity.responsibilities.assign']);

        $responsibilityId = $this->createResponsibility($ownerB, 'cross-account-assignment');
        $assignmentId = $this->actingAs($managerB)->postJson('/api/v1/identity/users/'.$subjectB->id.'/responsibilities', [
            'responsibility_id' => $responsibilityId,
        ])->assertAccepted()->json('assignment.id');

        $this->actingAs($ownerA)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/approve')
            ->assertNotFound();
        $this->actingAs($ownerA)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/reject')
            ->assertNotFound();

        $this->assertDatabaseHas('identity_membership_responsibilities', [
            'id' => $assignmentId,
            'status' => 'pending',
            'approved_by_user_id' => null,
        ]);

        self::assertNotSame($tenantA, $tenantB);
    }

    public function test_revoked_responsibility_assignment_stops_granting_permission(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'revoked-assignment-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $manager = $this->createMember($tenantId, 'Requester');
        $subject = $this->createMember($tenantId, 'Subject');
        $this->allowPermissions($tenantId, (int) $manager->id, ['identity.responsibilities.assign']);

        $responsibilityId = $this->createResponsibility($owner, 'revoked-assignment', [
            ['key' => 'catalog.product.view', 'effect' => 'allow'],
        ]);
        $assignmentId = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$subject->id.'/responsibilities', [
            'responsibility_id' => $responsibilityId,
        ])->assertAccepted()->json('assignment.id');

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/approve')
            ->assertOk()->assertJsonPath('assignment.status', 'active');

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertTrue($authorization->allowsForContext($tenantId, (int) $subject->id, 'catalog.product.view', []));

        $this->actingAs($owner)->deleteJson('/api/v1/identity/responsibility-assignments/'.$assignmentId)
            ->assertOk()->assertJsonPath('assignment.status', 'revoked');

        self::assertFalse($authorization->allowsForContext($tenantId, (int) $subject->id, 'catalog.product.view', []));
        $this->assertDatabaseHas('identity_responsibility_audit_events', [
            'tenant_id' => $tenantId,
            'subject_user_id' => $subject->id,
            'event_key' => 'responsibility.assignment_revoked',
        ]);
    }

    public function test_authorized_reviewer_can_reject_pending_assignment_without_granting_permission(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'rejected-assignment-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $manager = $this->createMember($tenantId, 'Requester');
        $subject = $this->createMember($tenantId, 'Subject');
        $this->allowPermissions($tenantId, (int) $manager->id, ['identity.responsibilities.assign']);

        $responsibilityId = $this->createResponsibility($owner, 'rejected-assignment', [
            ['key' => 'catalog.product.view', 'effect' => 'allow'],
        ]);
        $assignmentId = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$subject->id.'/responsibilities', [
            'responsibility_id' => $responsibilityId,
        ])->assertAccepted()->json('assignment.id');

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$assignmentId.'/reject', [
            'reason' => 'Insufficient business justification',
        ])->assertOk()->assertJsonPath('assignment.status', 'rejected');

        $this->assertDatabaseHas('identity_membership_responsibilities', [
            'id' => $assignmentId,
            'status' => 'rejected',
            'rejected_by_user_id' => $owner->id,
        ]);
        $this->assertDatabaseHas('identity_responsibility_audit_events', [
            'tenant_id' => $tenantId,
            'subject_user_id' => $subject->id,
            'event_key' => 'responsibility.assignment_rejected',
        ]);

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertFalse($authorization->allowsForContext($tenantId, (int) $subject->id, 'catalog.product.view', []));
    }

    private function createMember(string $tenantId, string $name): User
    {
        $member = User::factory()->create(['name' => $name]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $member;
    }

    /** @param list<string> $keys */
    private function allowPermissions(string $tenantId, int $userId, array $keys): void
    {
        foreach ($keys as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            self::assertNotNull($permissionId, 'Expected registered permission '.$key);

            DB::table('identity_user_permission_overrides')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'permission_id' => $permissionId,
                'effect' => 'allow',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** @param list<array{key: string, effect: string}> $permissions */
    private function createResponsibility(User $owner, string $code, array $permissions = []): int
    {
        return (int) $this->actingAs($owner)->postJson('/api/v1/identity/responsibilities', [
            'code' => $code,
            'name' => 'Test '.$code,
            'permissions' => $permissions,
        ])->assertCreated()->json('responsibility.id');
    }
}
