<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class UserWorkspaceApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_response_selects_workspace_from_stored_group_code(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'username' => 'amir',
            'group_code' => '1000',
            'sid' => 'amir2026100710000203',
        ])->save();

        $this->actingAs($user)
            ->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('workspace.key', 'owner')
            ->assertJsonPath('workspace.group_code', '1000')
            ->assertJsonMissingPath('user.sid');
    }

    public function test_user_without_group_code_has_no_selected_workspace(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('workspace', null);
    }
}
