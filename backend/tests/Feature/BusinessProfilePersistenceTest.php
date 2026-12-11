<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Settings\Application\Business\BusinessProfileRepository;
use Modules\Settings\Application\Business\SaveBusinessProfile;
use Modules\Settings\Domain\Business\BusinessProfile;
use Tests\TestCase;

final class BusinessProfilePersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_profile_persists_and_restores_organization_details(): void
    {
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

        app(SaveBusinessProfile::class)->execute('installation', $profile);
        $restored = app(BusinessProfileRepository::class)->get('installation');

        self::assertNotNull($restored);
        self::assertSame($profile->toArray(), $restored->toArray());
    }

    public function test_business_profile_is_one_record_for_the_installation(): void
    {
        $profiles = app(BusinessProfileRepository::class);
        $save = app(SaveBusinessProfile::class);

        $save->execute('legacy-context-a', new BusinessProfile(
            entityType: 'individual',
            name: 'A Store',
            address: 'Address A',
            phone: '+994501111111',
        ));
        $save->execute('legacy-context-b', new BusinessProfile(
            entityType: 'organization',
            name: 'B Store',
            address: 'Address B',
            phone: '+994502222222',
        ));

        $profileA = $profiles->get('legacy-context-a');
        $profileB = $profiles->get('legacy-context-b');
        self::assertNotNull($profileA);
        self::assertNotNull($profileB);
        self::assertSame('B Store', $profileA->name);
        self::assertSame('B Store', $profileB->name);
        self::assertSame('organization', $profileA->entityType);
        self::assertSame('organization', $profileB->entityType);
    }
}
