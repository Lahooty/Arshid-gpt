<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ChangeUserPositionTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_position_change_updates_position_and_regenerates_sid_preserving_creation_date(): void
    {
        Carbon::setTestNow('2026-10-09 14:35:00 UTC');

        $owner = User::factory()->create([
            'username' => 'site-owner',
            'position_code' => '1000',
            'sid' => 'site-owner2026100710000203',
        ]);
        $member = User::factory()->create([
            'username' => 'writer-1',
            'position_code' => '1060',
            'sid' => 'writer-12026100710600203',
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
            '/api/v1/identity/users/'.$member->id.'/position',
            ['position_code' => '1300'],
        );

        $response->assertOk()
            ->assertJsonPath('user.position_code', '1300')
            ->assertJsonPath('workspace.position_code', '1300')
            ->assertJsonPath('workspace.key', 'class-manager');

        $member->refresh();

        self::assertSame('writer-12026100713001435', $member->sid);
        self::assertSame('2026-10-07', $member->created_at->toDateString());
        self::assertSame('2026-10-09 14:35:00', $member->updated_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_non_owner_cannot_change_a_member_position(): void
    {
        $owner = User::factory()->create(['position_code' => '1000']);
        $actor = User::factory()->create(['position_code' => '1090']);
        $member = User::factory()->create(['position_code' => '1060']);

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
            '/api/v1/identity/users/'.$member->id.'/position',
            ['position_code' => '1300'],
        )->assertForbidden();

        $member->refresh();
        self::assertSame('1060', $member->position_code);
    }
}
