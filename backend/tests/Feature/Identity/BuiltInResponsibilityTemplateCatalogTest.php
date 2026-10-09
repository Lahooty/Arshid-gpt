<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Identity\Domain\Authorization\GroupCode;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class BuiltInResponsibilityTemplateCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_operational_template_has_registered_permissions(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Template Owner',
            'all-templates-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $response = $this->actingAs($owner)->getJson('/api/v1/identity/responsibility-templates')->assertOk();

        /** @var list<array{code: string, group_code: string, name: string, description: string, permissions: list<array{key: string, effect: string}>, ready: bool, missing_permissions: list<string>}> $templates */
        $templates = $response->json('templates');

        self::assertCount(32, $templates);
        self::assertSame([], array_values(array_filter(
            $templates,
            static fn (array $template): bool => $template['ready'] !== true || $template['missing_permissions'] !== [],
        )));
        self::assertContains('class-manager', array_column($templates, 'code'));
        self::assertContains('general-site-member', array_column($templates, 'code'));
        self::assertSame('1300', collect($templates)->firstWhere('code', 'general-site-member')['group_code']);
        self::assertSame(
            ['account.profile.view', 'orders.own.view'],
            array_column(collect($templates)->firstWhere('code', 'general-site-member')['permissions'], 'key'),
        );
        self::assertContains('warehouse-manager', array_column($templates, 'code'));
        self::assertContains('senior-content-writer', array_column($templates, 'code'));
        self::assertSame('1290', collect($templates)->firstWhere('code', 'class-manager')['group_code']);
        self::assertSame('1090', collect($templates)->firstWhere('code', 'senior-manager')['group_code']);
        self::assertSame('1100', collect($templates)->firstWhere('code', 'executive-manager')['group_code']);
        $this->assertSame('1000', $response->json('system_profiles.0.group_code'));
        $this->assertSame('accounts.owner_user_id', $response->json('system_profiles.0.authority_source'));
        $this->assertSame('1010', $response->json('system_profiles.1.group_code'));
        $this->assertSame('identity_super_admins', $response->json('system_profiles.1.authority_source'));
    }

    public function test_class_manager_uses_the_agreed_group_code_1290(): void
    {
        self::assertSame('1290', GroupCode::CLASS_MANAGER->value);
    }
}
