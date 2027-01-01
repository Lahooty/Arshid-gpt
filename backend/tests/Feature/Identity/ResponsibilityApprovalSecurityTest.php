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

    public function test_requester_cannot_approve_or_reject_their_own_assignment(): void
    {
        $owner = $this->owner('approval-separation');
        $manager = $this->member('Requester');
        $subject = $this->member('Subject');
        $this->allowPermissions((int) $manager->id, ['identity.responsibilities.assign', 'identity.responsibilities.approve']);
        $assignmentId = $this->assign($manager, $subject, $owner, 'approval-separation');
        $this->actingAs($manager)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/approve")->assertForbidden();
        $this->actingAs($manager)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/reject")->assertForbidden();
        $this->assertDatabaseHas('identity_user_responsibilities', ['id' => $assignmentId, 'status' => 'pending', 'approved_by_user_id' => null]);
        $this->actingAs($owner)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/approve")->assertOk()->assertJsonPath('assignment.status', 'active');
    }

    public function test_inactive_subject_cannot_receive_an_approved_responsibility(): void
    {
        $owner = $this->owner('inactive-subject');
        $manager = $this->member('Requester');
        $subject = $this->member('Subject');
        $this->allowPermissions((int) $manager->id, ['identity.responsibilities.assign']);
        $assignmentId = $this->assign($manager, $subject, $owner, 'inactive-subject');
        DB::table('users')->where('id', $subject->id)->update(['status' => 'inactive']);
        $this->actingAs($owner)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/approve")->assertStatus(409);
        $this->assertDatabaseHas('identity_user_responsibilities', ['id' => $assignmentId, 'status' => 'pending', 'approved_by_user_id' => null]);
    }

    public function test_unrelated_user_cannot_approve_an_assignment(): void
    {
        $owner = $this->owner('unrelated-reviewer');
        $manager = $this->member('Requester');
        $subject = $this->member('Subject');
        $stranger = $this->member('Unrelated reviewer');
        $this->allowPermissions((int) $manager->id, ['identity.responsibilities.assign']);
        $assignmentId = $this->assign($manager, $subject, $owner, 'unrelated-reviewer');
        $this->actingAs($stranger)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/approve")->assertForbidden();
        $this->assertDatabaseHas('identity_user_responsibilities', ['id' => $assignmentId, 'status' => 'pending']);
    }

    public function test_revoking_an_approved_responsibility_removes_its_permission_and_writes_audit(): void
    {
        $owner = $this->owner('revoked-assignment');
        $manager = $this->member('Requester');
        $subject = $this->member('Subject');
        $this->allowPermissions((int) $manager->id, ['identity.responsibilities.assign']);
        $responsibilityId = $this->createResponsibility($owner, 'revoked-assignment', [['key' => 'catalog.product.view', 'effect' => 'allow']]);
        $assignmentId = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$subject->id.'/responsibilities', ['responsibility_id' => $responsibilityId])->assertAccepted()->json('assignment.id');
        $this->actingAs($owner)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/approve")->assertOk();
        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertTrue($authorization->allowsForContext((int) $subject->id, 'catalog.product.view', []));
        $this->actingAs($owner)->deleteJson("/api/v1/identity/responsibility-assignments/{$assignmentId}")->assertOk()->assertJsonPath('assignment.status', 'revoked');
        self::assertFalse($authorization->allowsForContext((int) $subject->id, 'catalog.product.view', []));
        $this->assertDatabaseHas('identity_responsibility_audit_events', ['subject_user_id' => $subject->id, 'event_key' => 'responsibility.assignment_revoked']);
    }

    public function test_owner_can_reject_a_pending_assignment_without_granting_permission(): void
    {
        $owner = $this->owner('rejected-assignment');
        $manager = $this->member('Requester');
        $subject = $this->member('Subject');
        $this->allowPermissions((int) $manager->id, ['identity.responsibilities.assign']);
        $assignmentId = $this->assign($manager, $subject, $owner, 'rejected-assignment', [['key' => 'catalog.product.view', 'effect' => 'allow']]);
        $this->actingAs($owner)->postJson("/api/v1/identity/responsibility-assignments/{$assignmentId}/reject", ['reason' => 'Insufficient business justification'])
            ->assertOk()->assertJsonPath('assignment.status', 'rejected');
        $this->assertDatabaseHas('identity_user_responsibilities', ['id' => $assignmentId, 'status' => 'rejected', 'rejected_by_user_id' => $owner->id]);
        $this->assertDatabaseHas('identity_responsibility_audit_events', ['subject_user_id' => $subject->id, 'event_key' => 'responsibility.assignment_rejected']);
        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertFalse($authorization->allowsForContext((int) $subject->id, 'catalog.product.view', []));
    }

    private function owner(string $suffix): User
    {
        return app(BootstrapOwner::class)->execute('Owner', $suffix.'-owner@example.test', 'password', SiteCountryCode::AZ);
    }

    private function member(string $name): User
    {
        return User::factory()->create(['name' => $name]);
    }

    /** @param list<string> $keys */
    private function allowPermissions(int $userId, array $keys): void
    {
        foreach ($keys as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            self::assertNotNull($permissionId, 'Expected registered permission '.$key);
            DB::table('identity_user_permission_overrides')->insert(['user_id' => $userId, 'permission_id' => $permissionId, 'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @param list<array{key: string, effect: string}> $permissions */
    private function createResponsibility(User $owner, string $code, array $permissions = []): int
    {
        return (int) $this->actingAs($owner)->postJson('/api/v1/identity/responsibilities', ['code' => $code, 'name' => 'Test '.$code, 'permissions' => $permissions])->assertCreated()->json('responsibility.id');
    }

    /** @param list<array{key: string, effect: string}> $permissions */
    private function assign(User $manager, User $subject, User $owner, string $code, array $permissions = []): int
    {
        $responsibilityId = $this->createResponsibility($owner, $code, $permissions);

        return (int) $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$subject->id.'/responsibilities', ['responsibility_id' => $responsibilityId])->assertAccepted()->json('assignment.id');
    }
}
