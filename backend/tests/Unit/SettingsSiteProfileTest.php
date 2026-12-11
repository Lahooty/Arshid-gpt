<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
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

    public function test_reservation_is_not_implicitly_provisioned_and_can_be_explicitly_enabled_once(): void
    {
        $profile = SiteCapabilityProfile::for(SiteType::CORPORATE);

        self::assertFalse($profile->has(Capability::RESERVATION));

        $enabled = $profile->enable(Capability::RESERVATION);

        self::assertTrue($enabled->has(Capability::RESERVATION));
        self::assertFalse($profile->has(Capability::RESERVATION));
        self::assertSame($enabled, $enabled->enable(Capability::RESERVATION));
        self::assertCount(3, $enabled->capabilities);
    }

    public function test_site_profile_cannot_enable_another_site_types_specialized_capability(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SiteCapabilityProfile::for(SiteType::CORPORATE)->enable(Capability::COMMERCE);
    }

    public function test_stored_profile_rejects_missing_required_and_conflicting_capabilities(): void
    {
        try {
            SiteCapabilityProfile::fromStored(SiteType::EDUCATION, ['pages', 'blog']);
            self::fail('An education profile without its required capability must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('missing required', $exception->getMessage());
        }

        try {
            SiteCapabilityProfile::fromStored(SiteType::EDUCATION, ['pages', 'blog', 'education', 'commerce']);
            self::fail('A stored profile cannot mix incompatible site-type capabilities.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('another site type', $exception->getMessage());
        }

        try {
            SiteCapabilityProfile::fromStored(SiteType::PERSONAL, ['pages', 'blog', 'blog']);
            self::fail('Stored capability profiles cannot contain duplicate capabilities.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('duplicates', $exception->getMessage());
        }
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
