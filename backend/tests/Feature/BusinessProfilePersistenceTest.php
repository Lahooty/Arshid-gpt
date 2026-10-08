<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Settings\Application\Business\BusinessProfileRepository;
use Modules\Settings\Application\Business\SaveBusinessProfile;
use Modules\Settings\Domain\Business\BusinessProfile;
use Tests\TestCase;

final class BusinessProfilePersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_profile_persists_and_restores_organization_details(): void
    {
        $tenantId = (string) Str::uuid();
        $profile = new BusinessProfile(
            entityType: 'organization',
            name: 'Example Store LLC',
            registrationNumber: 'REG-123',
            nationalId: 'NAT-456',
            contactName: 'Store Manager',
            address: '10 Main Street, Baku',
            phone: '+994501234567',
            landline: '+994124445566',
            email: 'office@example.com',
            employeeCount: 12,
        );

        app(SaveBusinessProfile::class)->execute($tenantId, $profile);
        $restored = app(BusinessProfileRepository::class)->get($tenantId);

        self::assertNotNull($restored);
        self::assertSame($profile->toArray(), $restored->toArray());
    }

    public function test_business_profiles_are_isolated_per_site(): void
    {
        $profiles = app(BusinessProfileRepository::class);
        $save = app(SaveBusinessProfile::class);
        $tenantA = (string) Str::uuid();
        $tenantB = (string) Str::uuid();

        $save->execute($tenantA, new BusinessProfile(
            entityType: 'individual',
            name: 'A Store',
            address: 'Address A',
            phone: '+994501111111',
        ));
        $save->execute($tenantB, new BusinessProfile(
            entityType: 'organization',
            name: 'B Store',
            address: 'Address B',
            phone: '+994502222222',
        ));

        $profileA = $profiles->get($tenantA);
        $profileB = $profiles->get($tenantB);
        self::assertNotNull($profileA);
        self::assertNotNull($profileB);
        self::assertSame('A Store', $profileA->name);
        self::assertSame('B Store', $profileB->name);
        self::assertSame('individual', $profileA->entityType);
        self::assertSame('organization', $profileB->entityType);
    }
}
