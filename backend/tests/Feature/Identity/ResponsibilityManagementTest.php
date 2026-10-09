<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Authorization\AuthorizationService;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Domain\Authorization\ResponsibilityPolicyEvaluator;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class ResponsibilityManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_multiple_responsibilities_combine_only_after_each_assignment_is_approved(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'responsibility-owner@example.test', 'password', SiteCountryCode::AZ);
        $tenantId = (string) DB::table('accounts')->where('owner_user_id', $owner->id)->value('tenant_id');
        $manager = User::factory()->create(['name' => 'Manager']);
        $member = User::factory()->create(['name' => 'Content and SEO']);
        foreach ([$manager, $member] as $user) {
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId, 'user_id' => $user->id, 'status' => 'active',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([['content', 'publish', 'content.publish'], ['catalog.product.seo', 'update', 'catalog.product.seo.update']] as [$resource, $action, $key]) {
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                ['resource' => $resource, 'action' => $action, 'created_at' => now(), 'updated_at' => now()],
            );
        }

        $content = $this->actingAs($owner)->postJson('/api/v1/identity/responsibilities', [
            'code' => 'content-writer', 'name' => 'Content Writer',
            'permissions' => [['key' => 'content.publish', 'effect' => 'allow']],
            'scope' => ['mode' => 'allowlist', 'field' => 'category_id', 'values' => [4, 7]],
            'constraints' => ['max_discount_percent' => 10],
        ])->assertCreated()->json('responsibility.id');
        $seo = $this->actingAs($owner)->postJson('/api/v1/identity/responsibilities', [
            'code' => 'seo-specialist', 'name' => 'SEO Specialist',
            'permissions' => [['key' => 'catalog.product.seo.update', 'effect' => 'allow']],
        ])->assertCreated()->json('responsibility.id');

        $assignPermissionId = DB::table('identity_permissions')->where('key', 'identity.responsibilities.assign')->value('id');
        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId, 'user_id' => $manager->id, 'permission_id' => $assignPermissionId,
            'effect' => 'allow', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $contentAssignment = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$member->id.'/responsibilities', [
            'responsibility_id' => $content,
        ])->assertAccepted()->assertJsonPath('assignment.status', 'pending')->json('assignment.id');
        $seoAssignment = $this->actingAs($manager)->postJson('/api/v1/identity/users/'.$member->id.'/responsibilities', [
            'responsibility_id' => $seo,
        ])->assertAccepted()->assertJsonPath('assignment.status', 'pending')->json('assignment.id');

        $authorization = new AuthorizationService(new EloquentPermissionAssignmentRepository, new PermissionReducer);
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'content.publish'));
        self::assertFalse($authorization->allowsForContext(
            $tenantId, (int) $member->id, 'content.publish',
            ['category_id' => 4, 'discount_percent' => 10],
        ));
        self::assertFalse($authorization->allowsForContext($tenantId, (int) $member->id, 'catalog.product.seo.update', []));

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$contentAssignment.'/approve')
            ->assertOk()->assertJsonPath('assignment.status', 'active');
        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$seoAssignment.'/approve')
            ->assertOk()->assertJsonPath('assignment.status', 'active');

        // An assignment cannot grant access through the context-free check.
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'content.publish'));
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'catalog.product.seo.update'));

        self::assertTrue($authorization->allowsForContext(
            $tenantId, (int) $member->id, 'content.publish',
            ['category_id' => 4, 'discount_percent' => 10],
        ));
        self::assertFalse($authorization->allowsForContext(
            $tenantId, (int) $member->id, 'content.publish',
            ['category_id' => 8, 'discount_percent' => 5],
        ));
        self::assertFalse($authorization->allowsForContext(
            $tenantId, (int) $member->id, 'content.publish',
            ['category_id' => 4, 'discount_percent' => 11],
        ));
        self::assertTrue($authorization->allowsForContext($tenantId, (int) $member->id, 'catalog.product.seo.update', []));
    }

    public function test_template_catalog_and_audit_trail_are_available_to_the_owner(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'responsibility-template@example.test', 'password', SiteCountryCode::AZ);

        $this->actingAs($owner)->getJson('/api/v1/identity/responsibility-templates')
            ->assertOk()->assertJsonPath('templates.0.ready', true);

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-templates/content-writer', [
            'code' => 'content-writer-local',
            'scope' => ['mode' => 'allowlist', 'field' => 'category_id', 'values' => [4, 7]],
            'constraints' => ['max_discount_percent' => 10],
        ])->assertCreated()->assertJsonPath('responsibility.origin', 'template')->assertJsonPath('responsibility.version', 1);

        $this->actingAs($owner)->getJson('/api/v1/identity/responsibility-audit-events')
            ->assertOk()->assertJsonPath('events.0.event_key', 'responsibility.created');
    }

    public function test_scope_and_constraints_are_enforced_by_the_shared_evaluator(): void
    {
        $evaluator = new ResponsibilityPolicyEvaluator;
        $scope = ['mode' => 'allowlist', 'field' => 'category_id', 'values' => [4, 7]];
        $constraints = ['max_discount_percent' => 10, 'max_quantity' => 20];

        self::assertTrue($evaluator->allows($scope, $constraints, 15, ['category_id' => 4, 'discount_percent' => 10, 'quantity' => 20]));
        self::assertFalse($evaluator->allows($scope, $constraints, 15, ['category_id' => 8, 'discount_percent' => 5, 'quantity' => 1]));
        self::assertFalse($evaluator->allows($scope, $constraints, 15, ['category_id' => 4, 'discount_percent' => 11, 'quantity' => 1]));
        self::assertFalse($evaluator->allows(['mode' => 'assigned'], [], 15, ['assigned_user_id' => 16]));
    }

    public function test_responsibility_cannot_grant_owner_only_permission(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'responsibility-owner-only@example.test', 'password', SiteCountryCode::AZ);
        $this->actingAs($owner)->postJson('/api/v1/identity/responsibilities', [
            'code' => 'site-type', 'name' => 'Site Type',
            'permissions' => [['key' => 'settings.site.type.change', 'effect' => 'allow']],
        ])->assertUnprocessable();
    }
}
