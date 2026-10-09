<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class UserProfileSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_update_ignores_client_supplied_authority_and_account_fields(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Profile Security Owner',
            'profile-security-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')
            ->where('owner_user_id', $owner->id)
            ->value('tenant_id');

        $member = User::factory()->create([
            'name' => 'Before Name',
            'group_code' => '1280',
        ]);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->patchJson('/api/v1/user', [
                'name' => 'After Name',
                'group_code' => '1010',
                'tenant_id' => 'f4e5c7a2-31d9-4a7b-9f42-82f7a2a1c0de',
                'owner_user_id' => $member->id,
                'is_owner' => true,
                'grants_all_permissions' => true,
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'After Name')
            ->assertJsonPath('user.group_code', '1280');

        $this->assertDatabaseHas('identity_memberships', [
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
        ]);
        $this->assertDatabaseMissing('accounts', [
            'tenant_id' => 'f4e5c7a2-31d9-4a7b-9f42-82f7a2a1c0de',
            'owner_user_id' => $member->id,
        ]);
        self::assertSame($owner->id, DB::table('accounts')->where('tenant_id', $tenantId)->value('owner_user_id'));
    }
}
