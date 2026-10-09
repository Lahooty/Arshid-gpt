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

        $templates = $response->json('templates');

        self::assertCount(31, $templates);
        self::assertSame([], array_values(array_filter(
            $templates,
            static fn (array $template): bool => $template['ready'] !== true || $template['missing_permissions'] !== [],
        )));
        self::assertContains('class-manager', array_column($templates, 'code'));
        self::assertContains('warehouse-manager', array_column($templates, 'code'));
        self::assertContains('senior-content-writer', array_column($templates, 'code'));
        self::assertSame('1300', collect($templates)->firstWhere('code', 'class-manager')['group_code']);
        self::assertSame('1090', collect($templates)->firstWhere('code', 'senior-manager')['group_code']);
        self::assertSame('1100', collect($templates)->firstWhere('code', 'executive-manager')['group_code']);
    }

    public function test_class_manager_uses_the_agreed_group_code_1300(): void
    {
        self::assertSame('1300', GroupCode::CLASS_MANAGER->value);
    }
}
