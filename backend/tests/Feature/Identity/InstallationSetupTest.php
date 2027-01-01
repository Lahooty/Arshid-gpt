<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class InstallationSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_browser_setup_route_renders_the_persian_installation_form(): void
    {
        $this->get('/setup')
            ->assertOk()
            ->assertSee('راه‌اندازی آرشیدا')
            ->assertSee('ایجاد سایت و حساب مالک');
    }

    public function test_setup_status_reports_an_unconfigured_installation(): void
    {
        $this->getJson('/setup')
            ->assertOk()
            ->assertJsonPath('data.setup_required', true)
            ->assertJsonPath('data.installed', false);
    }

    public function test_setup_creates_the_only_owner_and_initial_site_profile_atomically(): void
    {
        $response = $this->postJson('/setup', [
            'owner_name' => 'Installation Owner',
            'owner_email' => 'installation-owner@example.test',
            'owner_username' => 'installationowner',
            'password' => 'A-Strong-Setup-Password-2026',
            'password_confirmation' => 'A-Strong-Setup-Password-2026',
            'country_code' => 'IE',
            'site_type' => 'service',
            'site_name' => 'Arshida Services',
            'site_title' => 'Arshida Services Website',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.installed', true)
            ->assertJsonPath('data.site.type', 'service')
            ->assertJsonPath('data.site.name', 'Arshida Services');

        self::assertSame(1, DB::table('identity_site_owner')->count());
        self::assertSame(1, DB::table('users')->count());
        self::assertDatabaseHas('site_profiles', ['id' => 1, 'site_type' => 'service']);
        self::assertDatabaseHas('site_identities', [
            'id' => 1,
            'name' => 'Arshida Services',
            'title' => 'Arshida Services Website',
        ]);
        $this->assertAuthenticated();
    }

    public function test_setup_cannot_be_repeated_after_the_owner_is_created(): void
    {
        $payload = [
            'owner_name' => 'First Owner',
            'owner_email' => 'first-owner@example.test',
            'password' => 'A-Strong-Setup-Password-2026',
            'password_confirmation' => 'A-Strong-Setup-Password-2026',
            'country_code' => 'IE',
            'site_type' => 'personal',
            'site_name' => 'Personal Site',
        ];

        $this->postJson('/setup', $payload)->assertCreated();
        $this->postJson('/setup', [
            ...$payload,
            'owner_email' => 'second-owner@example.test',
        ])->assertConflict();

        self::assertSame(1, DB::table('identity_site_owner')->count());
        self::assertSame(1, DB::table('users')->count());
    }

    public function test_setup_refuses_to_claim_ownership_when_legacy_users_already_exist(): void
    {
        User::factory()->create([
            'email' => 'legacy-user@example.test',
        ]);

        $this->postJson('/setup', [
            'owner_name' => 'New Owner',
            'owner_email' => 'new-owner@example.test',
            'password' => 'A-Strong-Setup-Password-2026',
            'password_confirmation' => 'A-Strong-Setup-Password-2026',
            'country_code' => 'IE',
            'site_type' => 'personal',
            'site_name' => 'New Site',
        ])->assertConflict();

        self::assertSame(0, DB::table('identity_site_owner')->count());
        self::assertSame(1, DB::table('users')->count());
    }

    public function test_invalid_setup_does_not_create_a_partial_owner(): void
    {
        $this->postJson('/setup', [
            'owner_name' => 'Incomplete Owner',
            'owner_email' => 'incomplete-owner@example.test',
            'password' => 'short',
            'password_confirmation' => 'short',
            'country_code' => 'IE',
            'site_type' => 'unknown',
            'site_name' => 'Incomplete Site',
        ])->assertUnprocessable();

        self::assertSame(0, DB::table('identity_site_owner')->count());
        self::assertSame(0, DB::table('users')->count());
    }
}
