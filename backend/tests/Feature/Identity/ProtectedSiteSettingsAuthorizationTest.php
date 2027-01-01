<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class ProtectedSiteSettingsAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_without_settings_permissions_cannot_read_or_update_protected_settings_routes(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'protected-settings-owner@example.test', 'password', SiteCountryCode::AZ);
        $member = $this->createMember();

        foreach ([
            '/api/v1/settings/site',
            '/api/v1/settings/site/identity',
            '/api/v1/settings/site/domain',
            '/api/v1/settings/site/seo',
            '/api/v1/settings/site/sitemap',
            '/api/v1/settings/site/urls',
        ] as $path) {
            $this->actingAs($member)->getJson($path)->assertForbidden();
            $this->actingAs($member)->patchJson($path, [])->assertForbidden();
        }
    }

    public function test_view_permission_does_not_authorize_settings_mutation(): void
    {
        $owner = app(BootstrapOwner::class)->execute('Owner', 'view-only-settings-owner@example.test', 'password', SiteCountryCode::AZ);
        $member = $this->createMember();

        $viewPermissionId = DB::table('identity_permissions')->where('key', 'settings.site.view')->value('id');
        self::assertNotNull($viewPermissionId);

        DB::table('identity_user_permission_overrides')->insert([
            'user_id' => $member->id,
            'permission_id' => $viewPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)->getJson('/api/v1/settings/site')->assertOk();
        $this->actingAs($member)->patchJson('/api/v1/settings/site', [])->assertForbidden();
    }

    private function createMember(): User
    {
        $member = User::factory()->create(['name' => 'Settings Member']);

        return $member;
    }
}
