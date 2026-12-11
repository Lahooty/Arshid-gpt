<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use InvalidArgumentException;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Identity\Domain\Authorization\SiteTypeGroupPolicy;
use PHPUnit\Framework\TestCase;

final class SiteTypeGroupPolicyTest extends TestCase
{
    public function test_common_groups_are_available_for_every_site_type(): void
    {
        $policy = new SiteTypeGroupPolicy;

        foreach (['personal', 'corporate', 'commerce', 'service', 'education', 'news'] as $siteType) {
            self::assertTrue($policy->allows($siteType, GroupCode::WRITER));
            self::assertTrue($policy->allows($siteType, GroupCode::GUEST));
            self::assertTrue($policy->allows($siteType, GroupCode::SITE_MEMBER));
        }
    }

    public function test_class_management_group_is_education_only_and_general_member_is_common(): void
    {
        $policy = new SiteTypeGroupPolicy;

        foreach (['personal', 'corporate', 'commerce', 'service', 'news'] as $siteType) {
            self::assertFalse($policy->allows($siteType, GroupCode::CLASS_MANAGER));
        }

        self::assertTrue($policy->allows('education', GroupCode::CLASS_MANAGER));

        foreach (['personal', 'corporate', 'commerce', 'service', 'education', 'news'] as $siteType) {
            self::assertTrue($policy->allows($siteType, GroupCode::SITE_MEMBER));
        }
    }

    public function test_commerce_groups_are_not_available_to_personal_or_education_sites(): void
    {
        $policy = new SiteTypeGroupPolicy;

        self::assertTrue($policy->allows('commerce', GroupCode::SALES));
        self::assertTrue($policy->allows('commerce', GroupCode::INVENTORY));
        self::assertFalse($policy->allows('personal', GroupCode::SALES));
        self::assertFalse($policy->allows('education', GroupCode::INVENTORY));
        self::assertFalse($policy->allows('news', GroupCode::INVENTORY));
    }

    public function test_education_groups_are_available_only_to_education_sites(): void
    {
        $policy = new SiteTypeGroupPolicy;

        self::assertTrue($policy->allows('education', GroupCode::STUDENT));
        self::assertTrue($policy->allows('education', GroupCode::TEACHER));
        self::assertTrue($policy->allows('education', GroupCode::CLASS_MANAGER));
        self::assertFalse($policy->allows('commerce', GroupCode::STUDENT));
        self::assertFalse($policy->allows('service', GroupCode::CLASS_MANAGER));
        self::assertFalse($policy->allows('news', GroupCode::STUDENT));
    }

    public function test_service_site_has_service_appropriate_groups_without_inventory(): void
    {
        $policy = new SiteTypeGroupPolicy;

        self::assertTrue($policy->allows('service', GroupCode::SALES));
        self::assertTrue($policy->allows('service', GroupCode::FINANCE));
        self::assertFalse($policy->allows('service', GroupCode::INVENTORY));
        self::assertFalse($policy->allows('service', GroupCode::STUDENT));
    }

    public function test_all_six_site_types_have_thirty_directed_migration_paths(): void
    {
        $policy = new SiteTypeGroupPolicy;
        $paths = $policy->migrationPaths();

        self::assertCount(30, $paths);
        self::assertCount(30, array_unique(array_map(
            static fn (array $path): string => $path['from'].'>'.$path['to'],
            $paths,
        )));

        foreach ($paths as $path) {
            self::assertNotSame($path['from'], $path['to']);
            self::assertContains($path['from'], ['personal', 'corporate', 'commerce', 'service', 'education', 'news']);
            self::assertContains($path['to'], ['personal', 'corporate', 'commerce', 'service', 'education', 'news']);
        }
    }

    public function test_unknown_site_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SiteTypeGroupPolicy)->availableGroupCodes('unknown');
    }
}
