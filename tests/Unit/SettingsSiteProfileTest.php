<?php

declare(strict_types=1);

namespace Tests\Unit;

use Modules\Settings\Domain\Site\Capability;
use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;
use PHPUnit\Framework\TestCase;

final class SettingsSiteProfileTest extends TestCase
{
    public function test_personal_and_corporate_only_receive_core_content_capabilities(): void
    {
        foreach ([SiteType::PERSONAL, SiteType::CORPORATE] as $type) {
            $profile = SiteCapabilityProfile::for($type);

            self::assertTrue($profile->has(Capability::PAGES));
            self::assertTrue($profile->has(Capability::BLOG));
            self::assertFalse($profile->has(Capability::COMMERCE));
            self::assertFalse($profile->has(Capability::SERVICE));
            self::assertFalse($profile->has(Capability::EDUCATION));
            self::assertFalse($profile->has(Capability::RESERVATION));
        }
    }

    public function test_specialized_site_types_receive_only_their_specialized_capability(): void
    {
        self::assertTrue(SiteCapabilityProfile::for(SiteType::COMMERCE)->has(Capability::COMMERCE));
        self::assertFalse(SiteCapabilityProfile::for(SiteType::COMMERCE)->has(Capability::EDUCATION));

        self::assertTrue(SiteCapabilityProfile::for(SiteType::SERVICE)->has(Capability::SERVICE));
        self::assertFalse(SiteCapabilityProfile::for(SiteType::SERVICE)->has(Capability::COMMERCE));

        self::assertTrue(SiteCapabilityProfile::for(SiteType::EDUCATION)->has(Capability::EDUCATION));
        self::assertFalse(SiteCapabilityProfile::for(SiteType::EDUCATION)->has(Capability::COMMERCE));
    }

    public function test_reservation_is_not_implicitly_provisioned_and_can_be_explicitly_enabled(): void
    {
        $profile = SiteCapabilityProfile::for(SiteType::CORPORATE);

        self::assertFalse($profile->has(Capability::RESERVATION));

        $enabled = $profile->enable(Capability::RESERVATION);

        self::assertTrue($enabled->has(Capability::RESERVATION));
        self::assertFalse($profile->has(Capability::RESERVATION));
    }

    public function test_profile_round_trips_through_stored_capability_values(): void
    {
        $original = SiteCapabilityProfile::for(SiteType::COMMERCE);
        $restored = SiteCapabilityProfile::fromStored(
            SiteType::COMMERCE,
            $original->capabilityValues(),
        );

        self::assertSame($original->capabilityValues(), $restored->capabilityValues());
    }
}
