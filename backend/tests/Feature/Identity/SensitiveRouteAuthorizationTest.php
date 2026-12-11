<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class SensitiveRouteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_without_explicit_permissions_is_denied_by_each_permission_protected_route(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Route Security Owner',
            'route-security-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')
            ->where('owner_user_id', $owner->id)
            ->value('tenant_id');

        $member = User::factory()->create(['name' => 'No Permission Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $routes = [
            ['GET', '/api/v1/identity/responsibilities'],
            ['POST', '/api/v1/identity/responsibilities'],
            ['GET', '/api/v1/identity/responsibility-templates'],
            ['POST', '/api/v1/identity/responsibility-templates/content-writer'],
            ['GET', '/api/v1/identity/responsibility-audit-events'],
            ['POST', '/api/v1/identity/users/999999/responsibilities'],
            ['POST', '/api/v1/identity/responsibility-assignments/999999/approve'],
            ['POST', '/api/v1/identity/responsibility-assignments/999999/reject'],
            ['DELETE', '/api/v1/identity/responsibility-assignments/999999'],
            ['GET', '/api/v1/identity/super-admins'],
            ['GET', '/api/v1/business/profile'],
            ['PATCH', '/api/v1/business/profile'],
            ['GET', '/api/v1/settings/site'],
            ['PATCH', '/api/v1/settings/site'],
            ['GET', '/api/v1/settings/site/identity'],
            ['PATCH', '/api/v1/settings/site/identity'],
            ['GET', '/api/v1/settings/site/domain'],
            ['PATCH', '/api/v1/settings/site/domain'],
            ['GET', '/api/v1/settings/site/seo'],
            ['PATCH', '/api/v1/settings/site/seo'],
            ['GET', '/api/v1/settings/site/sitemap'],
            ['PATCH', '/api/v1/settings/site/sitemap'],
            ['GET', '/api/v1/settings/site/urls'],
            ['PATCH', '/api/v1/settings/site/urls'],
        ];

        foreach ($routes as [$method, $path]) {
            $this->actingAs($member)
                ->json($method, $path, [])
                ->assertForbidden();
        }
    }
}
