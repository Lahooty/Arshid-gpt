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
            DB::table('identity_permissions')->insert([
                'resource' => $resource, 'action' => $action, 'key' => $key, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $content = $this->actingAs($owner)->postJson('/api/v1/identity/responsibilities', [
            'code' => 'content-writer', 'name' => 'Content Writer',
            'permissions' => [['key' => 'content.publish', 'effect' => 'allow']],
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
        self::assertFalse($authorization->allows($tenantId, (int) $member->id, 'catalog.product.seo.update'));

        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$contentAssignment.'/approve')
            ->assertOk()->assertJsonPath('assignment.status', 'active');
        $this->actingAs($owner)->postJson('/api/v1/identity/responsibility-assignments/'.$seoAssignment.'/approve')
            ->assertOk()->assertJsonPath('assignment.status', 'active');

        self::assertTrue($authorization->allows($tenantId, (int) $member->id, 'content.publish'));
        self::assertTrue($authorization->allows($tenantId, (int) $member->id, 'catalog.product.seo.update'));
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
