<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
            $selected = $selector->execute('installation', $siteType);
            $restored = $selector->current('installation');

            self::assertSame($siteType, $selected->siteType);
            self::assertSame($expectedCapabilities, $selected->capabilityValues());
            self::assertNotNull($restored);
            self::assertSame($siteType, $restored->siteType);
            self::assertSame($expectedCapabilities, $restored->capabilityValues());
        }
    }

    public function test_site_profile_is_a_single_installation_setting_not_tenant_isolated(): void
    {
        $selector = app(SelectSiteType::class);
        $selector->execute('legacy-context-a', SiteType::COMMERCE);
        $selector->execute('legacy-context-b', SiteType::EDUCATION);

        self::assertSame(SiteType::EDUCATION, $selector->current('legacy-context-a')->siteType);
        self::assertSame(SiteType::EDUCATION, $selector->current('legacy-context-b')->siteType);
        self::assertSame(['pages', 'blog', 'education'], $selector->current('legacy-context-a')->capabilityValues());
    }
}
