<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class SiteTypeMigrationAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_owner_cannot_inspect_or_retry_site_type_migrations(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Migration Owner',
            'migration-owner-security@example.test',
            'password',
            SiteCountryCode::AZ,
        );
        $tenantId = (string) DB::table('accounts')
            ->where('owner_user_id', $owner->id)
            ->value('tenant_id');

        $member = User::factory()->create(['name' => 'Ordinary Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->getJson('/api/v1/settings/site-type-migration')
            ->assertForbidden();

        $this->actingAs($member)
            ->postJson('/api/v1/settings/site-type-migration/retry')
            ->assertForbidden();

        $this->assertDatabaseMissing('identity_site_type_migrations', [
            'tenant_id' => $tenantId,
        ]);
    }
}
