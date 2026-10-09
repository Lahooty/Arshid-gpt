<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\SiteType;
use Tests\TestCase;

final class SiteProfilePersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_site_types_persist_and_restore_their_declared_capabilities(): void
    {
        $siteTypes = [
            [SiteType::PERSONAL, ['pages', 'blog']],
            [SiteType::CORPORATE, ['pages', 'blog']],
            [SiteType::COMMERCE, ['pages', 'blog', 'commerce']],
            [SiteType::SERVICE, ['pages', 'blog', 'service']],
            [SiteType::EDUCATION, ['pages', 'blog', 'education']],
            [SiteType::NEWS, ['pages', 'blog', 'news']],
        ];

        $selector = app(SelectSiteType::class);

        foreach ($siteTypes as [$siteType, $expectedCapabilities]) {
            $tenantId = (string) Str::uuid();

            $selected = $selector->execute($tenantId, $siteType);
            $restored = $selector->current($tenantId);

            self::assertSame($siteType, $selected->siteType);
            self::assertSame($expectedCapabilities, $selected->capabilityValues());
            self::assertNotNull($restored);
            self::assertSame($siteType, $restored->siteType);
            self::assertSame($expectedCapabilities, $restored->capabilityValues());
        }
    }

    public function test_site_profiles_are_isolated_per_tenant(): void
    {
        $selector = app(SelectSiteType::class);
        $tenantA = (string) Str::uuid();
        $tenantB = (string) Str::uuid();

        $selector->execute($tenantA, SiteType::COMMERCE);
        $selector->execute($tenantB, SiteType::EDUCATION);

        self::assertSame(SiteType::COMMERCE, $selector->current($tenantA)->siteType);
        self::assertSame(SiteType::EDUCATION, $selector->current($tenantB)->siteType);
        self::assertSame(['pages', 'blog', 'commerce'], $selector->current($tenantA)->capabilityValues());
        self::assertSame(['pages', 'blog', 'education'], $selector->current($tenantB)->capabilityValues());
    }
}
