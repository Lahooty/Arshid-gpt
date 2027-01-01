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
        $this->assertSame('identity_site_owner.user_id', $response->json('system_profiles.0.authority_source'));
        $this->assertSame('1010', $response->json('system_profiles.1.group_code'));
        $this->assertSame('identity_super_admins', $response->json('system_profiles.1.authority_source'));
    }

    public function test_class_manager_uses_the_agreed_group_code_1290(): void
    {
        self::assertSame('1290', GroupCode::CLASS_MANAGER->value);
    }

    public function test_exact_builtin_template_permission_matrix_matches_the_approved_contract(): void
    {
        $owner = app(BootstrapOwner::class)->execute(
            'Matrix Owner',
            'template-matrix-owner@example.test',
            'password',
            SiteCountryCode::AZ,
        );

        $response = $this->actingAs($owner)->getJson('/api/v1/identity/responsibility-templates')->assertOk();

        /** @var list<array{code: string, group_code: string, permissions: list<array{key: string, effect: string}>}> $templates */
        $templates = $response->json('templates');
        $actual = [];

        foreach ($templates as $template) {
            $permissions = array_column($template['permissions'], 'effect', 'key');
            ksort($permissions);
            $actual[$template['code']] = [
                'group_code' => $template['group_code'],
                'permissions' => $permissions,
            ];
        }

        ksort($actual);

        $expected = [
            'content-writer' => [
                'group_code' => '1060',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'catalog.product.content.update' => 'allow',
                ],
            ],
            'senior-content-writer' => [
                'group_code' => '1070',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'catalog.product.content.update' => 'allow',
                    'content.review' => 'allow',
                    'content.publish' => 'allow',
                ],
            ],
            'seo-specialist' => [
                'group_code' => '1080',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'catalog.product.seo.update' => 'allow',
                ],
            ],
            'content-publisher' => [
                'group_code' => '1070',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'content.publish' => 'allow',
                ],
            ],
            'sales' => [
                'group_code' => '1020',
                'permissions' => [
                    'orders.view' => 'allow',
                    'orders.create' => 'allow',
                    'orders.discount.apply' => 'allow',
                ],
            ],
            'finance' => [
                'group_code' => '1030',
                'permissions' => [
                    'orders.view' => 'allow',
                    'finance.payments.view' => 'allow',
                    'finance.invoices.view' => 'allow',
                    'reports.view' => 'allow',
                ],
            ],
            'inventory-operator' => [
                'group_code' => '1040',
                'permissions' => [
                    'inventory.stock.view' => 'allow',
                    'inventory.stock.record' => 'allow',
                ],
            ],
            'warehouse-manager' => [
                'group_code' => '1040',
                'permissions' => [
                    'inventory.stock.view' => 'allow',
                    'inventory.stock.record' => 'allow',
                    'inventory.stock.adjust' => 'allow',
                    'procurement.suppliers.view' => 'allow',
                ],
            ],
            'logistics-coordinator' => [
                'group_code' => '1050',
                'permissions' => [
                    'orders.view' => 'allow',
                    'logistics.shipment.prepare' => 'allow',
                    'logistics.shipment.dispatch' => 'allow',
                ],
            ],
            'customer-support' => [
                'group_code' => '1130',
                'permissions' => [
                    'customer.support.view' => 'allow',
                    'customer.support.reply' => 'allow',
                ],
            ],
            'order-manager' => [
                'group_code' => '1140',
                'permissions' => [
                    'orders.view' => 'allow',
                    'orders.update' => 'allow',
                    'orders.refund.request' => 'allow',
                ],
            ],
            'refund-reviewer' => [
                'group_code' => '1030',
                'permissions' => [
                    'orders.view' => 'allow',
                    'orders.refund.approve' => 'allow',
                ],
            ],
            'procurement' => [
                'group_code' => '1150',
                'permissions' => [
                    'procurement.suppliers.view' => 'allow',
                    'procurement.purchase_orders.manage' => 'allow',
                    'inventory.stock.view' => 'allow',
                ],
            ],
            'marketing' => [
                'group_code' => '1160',
                'permissions' => [
                    'marketing.campaigns.view' => 'allow',
                    'marketing.campaigns.manage' => 'allow',
                    'catalog.product.view' => 'allow',
                    'catalog.product.seo.update' => 'allow',
                ],
            ],
            'product-catalog-manager' => [
                'group_code' => '1110',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'catalog.product.create' => 'allow',
                    'catalog.product.content.update' => 'allow',
                    'catalog.product.price.view' => 'allow',
                    'catalog.product.price.update' => 'allow',
                ],
            ],
            'data-entry' => [
                'group_code' => '1120',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'catalog.product.content.update' => 'allow',
                ],
            ],
            'site-page-designer' => [
                'group_code' => '1170',
                'permissions' => [
                    'site.pages.view' => 'allow',
                    'site.pages.update' => 'allow',
                    'media.manage' => 'allow',
                ],
            ],
            'developer' => [
                'group_code' => '1180',
                'permissions' => [
                    'integrations.view' => 'allow',
                    'integrations.manage' => 'allow',
                ],
            ],
            'senior-manager' => [
                'group_code' => '1090',
                'permissions' => [
                    'identity.members.view' => 'allow',
                    'orders.view' => 'allow',
                    'inventory.stock.view' => 'allow',
                    'logistics.shipment.prepare' => 'allow',
                    'reports.view' => 'allow',
                ],
            ],
            'executive-manager' => [
                'group_code' => '1100',
                'permissions' => [
                    'settings.site.view' => 'allow',
                    'analytics.view' => 'allow',
                    'reports.view' => 'allow',
                    'identity.members.view' => 'allow',
                    'identity.responsibilities.view' => 'allow',
                ],
            ],
            'site-manager' => [
                'group_code' => '1190',
                'permissions' => [
                    'settings.site.view' => 'allow',
                    'settings.site.update' => 'allow',
                    'identity.members.view' => 'allow',
                    'identity.responsibilities.view' => 'allow',
                ],
            ],
            'human-resources' => [
                'group_code' => '1200',
                'permissions' => [
                    'identity.members.view' => 'allow',
                    'identity.members.invite' => 'allow',
                ],
            ],
            'quality-control' => [
                'group_code' => '1210',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                    'catalog.product.review' => 'allow',
                    'orders.view' => 'allow',
                ],
            ],
            'analyst-reporting' => [
                'group_code' => '1220',
                'permissions' => [
                    'analytics.view' => 'allow',
                    'reports.view' => 'allow',
                ],
            ],
            'auditor' => [
                'group_code' => '1230',
                'permissions' => [
                    'audit.view' => 'allow',
                    'reports.view' => 'allow',
                ],
            ],
            'integration-manager' => [
                'group_code' => '1240',
                'permissions' => [
                    'integrations.view' => 'allow',
                    'integrations.manage' => 'allow',
                ],
            ],
            'student' => [
                'group_code' => '1250',
                'permissions' => [
                    'learning.course.view' => 'allow',
                    'learning.enrollment.own.view' => 'allow',
                    'learning.class.own.view' => 'allow',
                ],
            ],
            'teacher' => [
                'group_code' => '1260',
                'permissions' => [
                    'learning.course.view' => 'allow',
                    'learning.class.assigned.view' => 'allow',
                    'learning.attendance.manage' => 'allow',
                    'learning.assignment.manage' => 'allow',
                ],
            ],
            'subscriber' => [
                'group_code' => '1270',
                'permissions' => [
                    'account.profile.view' => 'allow',
                    'orders.own.view' => 'allow',
                ],
            ],
            'general-site-member' => [
                'group_code' => '1300',
                'permissions' => [
                    'account.profile.view' => 'allow',
                    'orders.own.view' => 'allow',
                ],
            ],
            'guest' => [
                'group_code' => '1280',
                'permissions' => [
                    'catalog.product.view' => 'allow',
                ],
            ],
            'class-manager' => [
                'group_code' => '1290',
                'permissions' => [
                    'learning.course.view' => 'allow',
                    'learning.class.view' => 'allow',
                    'learning.class.manage' => 'allow',
                    'learning.enrollment.manage' => 'allow',
                    'learning.attendance.view' => 'allow',
                    'learning.attendance.manage' => 'allow',
                ],
            ],
        ];

        foreach ($expected as &$template) {
            ksort($template['permissions']);
        }
        unset($template);
        ksort($expected);

        self::assertSame($expected, $actual);
    }
}
