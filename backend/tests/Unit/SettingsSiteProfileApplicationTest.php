<?php

declare(strict_types=1);

namespace Tests\Unit;

use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Application\Site\SiteProfileRepository;
use Modules\Settings\Domain\Site\Capability;
use Modules\Settings\Domain\Site\SiteCapabilityProfile;
use Modules\Settings\Domain\Site\SiteType;
use PHPUnit\Framework\TestCase;

final class SettingsSiteProfileApplicationTest extends TestCase
{
    public function test_select_site_type_persists_only_the_profile_capabilities(): void
    {
        $repository = new class implements SiteProfileRepository {
            public ?SiteCapabilityProfile $saved = null;

            public function save(string $tenantId, SiteCapabilityProfile $profile): void
            {
                $this->saved = $profile;
            }

            public function get(string $tenantId): ?SiteCapabilityProfile
            {
                return $this->saved;
            }
        };

        $service = new SelectSiteType($repository);
        $profile = $service->execute('tenant-1', SiteType::CORPORATE);

        self::assertSame(SiteType::CORPORATE, $profile->siteType);
        self::assertSame(['pages', 'blog'], $profile->capabilityValues());
        self::assertFalse($profile->has(Capability::COMMERCE));
        self::assertSame($profile, $repository->saved);
    }

    public function test_current_reads_the_tenant_profile_through_the_contract(): void
    {
        $profile = SiteCapabilityProfile::for(SiteType::EDUCATION);

        $repository = new class($profile) implements SiteProfileRepository {
            public function __construct(private SiteCapabilityProfile $profile) {}

            public function save(string $tenantId, SiteCapabilityProfile $profile): void {}

            public function get(string $tenantId): ?SiteCapabilityProfile
            {
                return $this->profile;
            }
        };

        self::assertSame($profile, (new SelectSiteType($repository))->current('tenant-1'));
    }
}
