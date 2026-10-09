<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class ChangeUserGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_group_change_updates_group_and_regenerates_sid_preserving_creation_date(): void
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

        $tenantId = (string) Str::uuid();
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'name' => 'Test Site',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$owner, $member] as $user) {
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $response = $this->actingAs($owner)->patchJson(
            '/api/v1/identity/users/'.$member->id.'/group',
            ['group_code' => '1290'],
        );

        $response->assertOk()
            ->assertJsonPath('user.group_code', '1290')
            ->assertJsonPath('workspace.group_code', '1290')
            ->assertJsonPath('workspace.key', 'class-manager');

        $member->refresh();

        self::assertMatchesRegularExpression('/^writer-12026100712901435[A-F0-9]{12}$/', $member->sid);
        self::assertSame('2026-10-07', $member->created_at->toDateString());
        self::assertSame('2026-10-09 14:35:00', $member->updated_at->format('Y-m-d H:i:s'));
        self::assertSame(1, DB::table('identity_memberships')->where('user_id', $member->id)->count());
        self::assertSame(2, DB::table('identity_memberships')->where('tenant_id', $tenantId)->count());

        Carbon::setTestNow();
    }

    public function test_non_owner_cannot_change_a_member_group(): void
    {
        $owner = User::factory()->create(['group_code' => '1000']);
        $actor = User::factory()->create(['group_code' => '1090']);
        $member = User::factory()->create(['group_code' => '1060']);

        $tenantId = (string) Str::uuid();
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'name' => 'Test Site',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$owner, $actor, $member] as $user) {
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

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

        $tenantId = (string) Str::uuid();
        DB::table('accounts')->insert([
            'tenant_id' => $tenantId,
            'owner_user_id' => $owner->id,
            'name' => 'Commerce Site',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$owner, $member] as $user) {
            DB::table('identity_memberships')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        app(SelectSiteType::class)->execute($tenantId, SiteType::COMMERCE);

        $this->actingAs($owner)->patchJson(
            '/api/v1/identity/users/'.$member->id.'/group',
            ['group_code' => '1290'],
        )->assertUnprocessable();

        $member->refresh();
        self::assertSame('1060', $member->group_code);
    }
}
