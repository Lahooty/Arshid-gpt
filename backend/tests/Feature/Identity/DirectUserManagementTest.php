<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class DirectUserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_is_created_directly_without_membership_or_invitation_records(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Direct Owner', 'direct-owner@example.test', 'StrongPass9!', SiteCountryCode::AZ);
        $role = $this->actingAs($owner)->postJson('/api/v1/identity/roles', [
            'name' => 'Direct Editor',
            'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow']],
        ])->assertCreated()->json();
        $group = $this->actingAs($owner)->postJson('/api/v1/identity/groups', [
            'name' => 'Direct Editors',
            'role_ids' => [$role['id']],
        ])->assertCreated()->json();

        $response = $this->actingAs($owner)->postJson('/api/v1/identity/users', [
            'name' => 'New Direct User',
            'email' => 'new-direct-user@example.test',
            'password' => 'NewUserPass9!',
            'password_confirmation' => 'NewUserPass9!',
            'role_id' => $role['id'],
            'group_id' => $group['id'],
        ])->assertCreated()->assertJsonPath('user.email', 'new-direct-user@example.test');

        $userId = (int) $response->json('user.id');
        $this->assertDatabaseHas('identity_user_roles', ['user_id' => $userId, 'role_id' => $role['id']]);
        $this->assertDatabaseHas('identity_user_groups', ['user_id' => $userId, 'group_id' => $group['id']]);
        self::assertFalse(Schema::hasTable('identity_memberships'));
        self::assertFalse(Schema::hasTable('identity_membership_responsibilities'));
        self::assertFalse(Schema::hasTable('identity_invitations'));
        self::assertTrue(Schema::hasTable('identity_membership_history'));
        self::assertTrue(Schema::hasTable('identity_responsibility_assignment_history'));
        self::assertTrue(Schema::hasTable('identity_invitation_history'));
    }

    public function test_suspension_and_restoration_change_the_user_record_directly(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Status Owner', 'status-owner@example.test', 'StrongPass9!', SiteCountryCode::AZ);
        $user = User::factory()->create(['status' => 'active']);
        DB::table('sessions')->insert([
            'id' => 'direct-user-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'Direct user test',
            'payload' => 'session-payload',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$user->id.'/status', ['status' => 'suspended'])
            ->assertOk()->assertJsonPath('user.status', 'suspended');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'status' => 'suspended']);
        $this->assertDatabaseMissing('sessions', ['id' => 'direct-user-session']);

        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$user->id.'/status', ['status' => 'active'])
            ->assertOk()->assertJsonPath('user.status', 'active');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'status' => 'active']);
    }

    public function test_owner_cannot_be_suspended_or_deactivated(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Protected Owner', 'protected-owner-direct@example.test', 'StrongPass9!', SiteCountryCode::AZ);
        $this->actingAs($owner)->patchJson('/api/v1/identity/users/'.$owner->id.'/status', ['status' => 'suspended'])->assertForbidden();
        $this->actingAs($owner)->postJson('/api/v1/identity/users/'.$owner->id.'/deletion-preview')->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $owner->id, 'status' => 'active', 'deleted_at' => null]);
    }
}
