<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ChangeUserGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_change_group_and_direct_group_membership_is_user_scoped(): void
    {
        Carbon::setTestNow('2026-10-09 14:35:00 UTC');

        $owner = User::factory()->create([
            'username' => 'site-owner',
            'group_code' => '1000',
            'sid' => 'site-owner2026100710000203ABCDEF012345',
        ]);
        $member = User::factory()->create([
            'username' => 'writer-1',
            'group_code' => '1060',
            'sid' => 'writer-12026100710600203ABCDEF012346',
            'created_at' => Carbon::parse('2026-10-07 02:03:00 UTC'),
        ]);

        DB::table('identity_site_owner')->insert([
            'user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('site_profiles')->insert([
            'id' => 1,
            'site_type' => 'education',
            'capabilities' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $groupId = DB::table('identity_groups')->insertGetId([
            'name' => 'Writers',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('identity_user_groups')->insert([
            'user_id' => $member->id,
            'group_id' => $groupId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->actingAs($owner)->patchJson(
            '/api/v1/identity/users/'.$member->id.'/group',
            ['group_code' => '1290'],
        );

        $response->assertOk()
            ->assertJsonPath('user.group_code', '1290')
            ->assertJsonPath('workspace.group_code', '1290')
            ->assertJsonPath('workspace.key', 'class-manager');

        $member->refresh();

        self::assertMatchesRegularExpression('/^writer12026100712901435[A-F0-9]{12}$/', $member->sid);
        self::assertSame('2026-10-07', $member->created_at->toDateString());
        self::assertSame('2026-10-09 14:35:00', $member->updated_at->format('Y-m-d H:i:s'));
        self::assertDatabaseHas('identity_user_groups', ['user_id' => $member->id, 'group_id' => $groupId]);
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_groups', 'tenant_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_user_groups', 'tenant_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_user_groups', 'membership_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_group_roles', 'tenant_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_roles', 'tenant_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_user_roles', 'membership_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_user_permission_overrides', 'tenant_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_super_admins', 'tenant_id'));
        self::assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('identity_authority_audit_events', 'tenant_id'));

        Carbon::setTestNow();
    }

    public function test_non_owner_cannot_change_a_member_group(): void
    {
        $owner = User::factory()->create(['group_code' => '1000']);
        $actor = User::factory()->create(['group_code' => '1090']);
        $member = User::factory()->create(['group_code' => '1060']);

        DB::table('identity_site_owner')->insert([
            'user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($actor)->patchJson(
            '/api/v1/identity/users/'.$member->id.'/group',
            ['group_code' => '1290'],
        )->assertForbidden();

        $member->refresh();
        self::assertSame('1060', $member->group_code);
    }

    public function test_site_type_blocks_assigning_an_incompatible_group(): void
    {
        $owner = User::factory()->create([
            'username' => 'commerce-owner',
            'group_code' => '1000',
        ]);
        $member = User::factory()->create([
            'username' => 'commerce-member',
            'group_code' => '1060',
        ]);

        DB::table('identity_site_owner')->insert([
            'user_id' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('site_profiles')->insert([
            'id' => 1,
            'site_type' => 'commerce',
            'capabilities' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($owner)->patchJson(
            '/api/v1/identity/users/'.$member->id.'/group',
            ['group_code' => '1290'],
        )->assertUnprocessable();

        $member->refresh();
        self::assertSame('1060', $member->group_code);
    }
}
