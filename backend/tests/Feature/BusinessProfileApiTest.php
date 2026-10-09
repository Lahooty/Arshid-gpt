<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class BusinessProfileApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_commerce_site_owner_can_save_and_read_business_profile(): void
    {
        $user = app(BootstrapOwner::class)->execute(
            'Store Owner',
            'owner@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $this->actingAs($user);

        $account = app(CurrentAccount::class)->forUser((int) $user->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::COMMERCE);

        $payload = [
            'entity_type' => 'organization',
            'name' => 'Example Store',
            'registration_number' => 'REG-123',
            'national_id' => 'NAT-456',
            'contact_name' => 'Store Manager',
            'address' => '10 Main Street, Baku',
            'phone' => '+994501234567',
            'landline' => '+994124445566',
            'email' => 'office@example.com',
            'employee_count' => 12,
        ];

        $this->patchJson('/api/v1/business/profile', $payload)
            ->assertOk()
            ->assertJsonPath('profile.name', 'Example Store')
            ->assertJsonPath('profile.employee_count', 12);

        $this->getJson('/api/v1/business/profile')
            ->assertOk()
            ->assertJsonPath('profile.entity_type', 'organization')
            ->assertJsonPath('profile.address', '10 Main Street, Baku')
            ->assertJsonPath('profile.phone', '+994501234567');
    }


    public function test_non_owner_without_business_profile_permission_cannot_read_or_update_profile(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Store Owner',
            'permission-owner@example.com',
            'password',
            SiteCountryCode::AZ,
        );

        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::COMMERCE);

        $member = User::factory()->create();
        DB::table('identity_memberships')->insert([
            'tenant_id' => (string) $account->tenant_id,
            'user_id' => (int) $member->getAuthIdentifier(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)
            ->getJson('/api/v1/business/profile')
            ->assertForbidden();

        $this->patchJson('/api/v1/business/profile', [
            'entity_type' => 'organization',
            'name' => 'Unauthorized Change',
            'address' => 'Unauthorized address',
            'phone' => '+994501234567',
        ])->assertForbidden();

        self::assertDatabaseMissing('tenant_business_profiles', [
            'tenant_id' => (string) $account->tenant_id,
            'name' => 'Unauthorized Change',
        ]);
    }

    public function test_non_commerce_site_cannot_access_business_profile(): void
    {
        $user = app(BootstrapOwner::class)->execute(
            'Personal Owner',
            'personal@example.com',
            'password',
            SiteCountryCode::AZ,
        );
        $this->actingAs($user);

        $account = app(CurrentAccount::class)->forUser((int) $user->getAuthIdentifier());
        self::assertNotNull($account);
        app(SelectSiteType::class)->execute((string) $account->tenant_id, SiteType::PERSONAL);

        $this->getJson('/api/v1/business/profile')->assertStatus(409);
    }
}
