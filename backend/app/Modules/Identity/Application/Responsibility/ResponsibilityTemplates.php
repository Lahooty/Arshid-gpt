<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Responsibility;

use Illuminate\Support\Facades\DB;

final class ResponsibilityTemplates
{
    /** @return array<string, array{name: string, group_code: ?string, description: string, permissions: list<array{key: string, effect: string}>}> */
    private function definitions(): array
    {
        return [
            'content-writer' => [
                'name' => 'Content Writer',
                'group_code' => '1060',
                'description' => 'Create and update product content; publishing remains a separate capability.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.content.update', 'effect' => 'allow']],
            ],
            'senior-content-writer' => [
                'name' => 'Senior Writer / Content Manager',
                'group_code' => '1070',
                'description' => 'Manage editorial content, review drafts, and publish approved content.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.content.update', 'effect' => 'allow'], ['key' => 'content.review', 'effect' => 'allow'], ['key' => 'content.publish', 'effect' => 'allow']],
            ],
            'seo-specialist' => [
                'name' => 'SEO Specialist',
                'group_code' => '1080',
                'description' => 'Review and update product SEO metadata.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.seo.update', 'effect' => 'allow']],
            ],
            'content-publisher' => [
                'name' => 'Content Publisher',
                'group_code' => '1070',
                'description' => 'Publish approved content without content-management or site-ownership authority.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'content.publish', 'effect' => 'allow']],
            ],
            'sales' => [
                'name' => 'Sales',
                'group_code' => '1020',
                'description' => 'View and create sales orders, with bounded discount capability.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'orders.create', 'effect' => 'allow'], ['key' => 'orders.discount.apply', 'effect' => 'allow']],
            ],
            'finance' => [
                'name' => 'Finance',
                'group_code' => '1030',
                'description' => 'Read financial records and invoices; no site ownership or user administration.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'finance.payments.view', 'effect' => 'allow'], ['key' => 'finance.invoices.view', 'effect' => 'allow'], ['key' => 'reports.view', 'effect' => 'allow']],
            ],
            'inventory-operator' => [
                'name' => 'Inventory Operator',
                'group_code' => '1040',
                'description' => 'View inventory and record stock movements without stock-adjustment authority.',
                'permissions' => [['key' => 'inventory.stock.view', 'effect' => 'allow'], ['key' => 'inventory.stock.record', 'effect' => 'allow']],
            ],
            'warehouse-manager' => [
                'name' => 'Warehouse Manager',
                'group_code' => '1040',
                'description' => 'Manage warehouse stock and approve controlled stock adjustments.',
                'permissions' => [['key' => 'inventory.stock.view', 'effect' => 'allow'], ['key' => 'inventory.stock.record', 'effect' => 'allow'], ['key' => 'inventory.stock.adjust', 'effect' => 'allow'], ['key' => 'procurement.suppliers.view', 'effect' => 'allow']],
            ],
            'logistics-coordinator' => [
                'name' => 'Logistics Coordinator',
                'group_code' => '1050',
                'description' => 'Prepare and dispatch shipments and view the orders required for fulfillment.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'logistics.shipment.prepare', 'effect' => 'allow'], ['key' => 'logistics.shipment.dispatch', 'effect' => 'allow']],
            ],
            'customer-support' => [
                'name' => 'Customer Support',
                'group_code' => '1130',
                'description' => 'View support-related customer data and reply to customers.',
                'permissions' => [['key' => 'customer.support.view', 'effect' => 'allow'], ['key' => 'customer.support.reply', 'effect' => 'allow']],
            ],
            'order-manager' => [
                'name' => 'Order Manager',
                'group_code' => '1140',
                'description' => 'Manage order lifecycle and request refunds; refund approval remains a distinct permission.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'orders.update', 'effect' => 'allow'], ['key' => 'orders.refund.request', 'effect' => 'allow']],
            ],
            'refund-reviewer' => [
                'name' => 'Refund Reviewer',
                'group_code' => '1030',
                'description' => 'Review and approve refund requests; workflow separation-of-duties rules still apply.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'orders.refund.approve', 'effect' => 'allow']],
            ],
            'procurement' => [
                'name' => 'Procurement',
                'group_code' => '1150',
                'description' => 'View suppliers and manage purchase orders.',
                'permissions' => [['key' => 'procurement.suppliers.view', 'effect' => 'allow'], ['key' => 'procurement.purchase_orders.manage', 'effect' => 'allow'], ['key' => 'inventory.stock.view', 'effect' => 'allow']],
            ],
            'marketing' => [
                'name' => 'Marketing',
                'group_code' => '1160',
                'description' => 'Manage marketing campaigns and view product SEO information.',
                'permissions' => [['key' => 'marketing.campaigns.view', 'effect' => 'allow'], ['key' => 'marketing.campaigns.manage', 'effect' => 'allow'], ['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.seo.update', 'effect' => 'allow']],
            ],
            'product-catalog-manager' => [
                'name' => 'Product and Catalog Manager',
                'group_code' => '1110',
                'description' => 'Manage product records and pricing without site-type or ownership authority.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.create', 'effect' => 'allow'], ['key' => 'catalog.product.content.update', 'effect' => 'allow'], ['key' => 'catalog.product.price.view', 'effect' => 'allow'], ['key' => 'catalog.product.price.update', 'effect' => 'allow']],
            ],
            'data-entry' => [
                'name' => 'Data Entry',
                'group_code' => '1120',
                'description' => 'Enter and update routine product information.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.content.update', 'effect' => 'allow']],
            ],
            'site-page-designer' => [
                'name' => 'Site and Page Designer',
                'group_code' => '1170',
                'description' => 'Edit structured pages and manage media without arbitrary code execution.',
                'permissions' => [['key' => 'site.pages.view', 'effect' => 'allow'], ['key' => 'site.pages.update', 'effect' => 'allow'], ['key' => 'media.manage', 'effect' => 'allow']],
            ],
            'developer' => [
                'name' => 'Developer',
                'group_code' => '1180',
                'description' => 'View integration configuration and manage explicitly registered integrations; no implicit administrator rights.',
                'permissions' => [['key' => 'integrations.view', 'effect' => 'allow'], ['key' => 'integrations.manage', 'effect' => 'allow']],
            ],
            'senior-manager' => [
                'name' => 'Senior Manager',
                'group_code' => '1090',
                'description' => 'Coordinate assigned teams and operational handoffs without site-ownership or unrestricted administration.',
                'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow'], ['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'inventory.stock.view', 'effect' => 'allow'], ['key' => 'logistics.shipment.prepare', 'effect' => 'allow'], ['key' => 'reports.view', 'effect' => 'allow']],
            ],
            'executive-manager' => [
                'name' => 'Executive Manager',
                'group_code' => '1100',
                'description' => 'Review site-level operational performance and ordinary settings without ownership-only authority.',
                'permissions' => [['key' => 'settings.site.view', 'effect' => 'allow'], ['key' => 'analytics.view', 'effect' => 'allow'], ['key' => 'reports.view', 'effect' => 'allow'], ['key' => 'identity.members.view', 'effect' => 'allow'], ['key' => 'identity.responsibilities.view', 'effect' => 'allow']],
            ],
            'site-manager' => [
                'name' => 'Site Manager',
                'group_code' => '1190',
                'description' => 'Manage ordinary site settings and review member access without ownership-only controls.',
                'permissions' => [['key' => 'settings.site.view', 'effect' => 'allow'], ['key' => 'settings.site.update', 'effect' => 'allow'], ['key' => 'identity.members.view', 'effect' => 'allow'], ['key' => 'identity.responsibilities.view', 'effect' => 'allow']],
            ],
            'human-resources' => [
                'name' => 'Human Resources',
                'group_code' => '1200',
                'description' => 'View members and invite eligible users; privileged access changes remain separately controlled.',
                'permissions' => [['key' => 'identity.members.view', 'effect' => 'allow'], ['key' => 'identity.members.invite', 'effect' => 'allow']],
            ],
            'quality-control' => [
                'name' => 'Quality Control',
                'group_code' => '1210',
                'description' => 'Review product records and view orders needed for quality checks.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.review', 'effect' => 'allow'], ['key' => 'orders.view', 'effect' => 'allow']],
            ],
            'analyst-reporting' => [
                'name' => 'Analyst and Reporting',
                'group_code' => '1220',
                'description' => 'Read analytics and operational reports.',
                'permissions' => [['key' => 'analytics.view', 'effect' => 'allow'], ['key' => 'reports.view', 'effect' => 'allow']],
            ],
            'auditor' => [
                'name' => 'Auditor',
                'group_code' => '1230',
                'description' => 'Read audit events and reports without operational write permissions.',
                'permissions' => [['key' => 'audit.view', 'effect' => 'allow'], ['key' => 'reports.view', 'effect' => 'allow']],
            ],
            'integration-manager' => [
                'name' => 'Integration Manager',
                'group_code' => '1240',
                'description' => 'Review and configure registered integrations.',
                'permissions' => [['key' => 'integrations.view', 'effect' => 'allow'], ['key' => 'integrations.manage', 'effect' => 'allow']],
            ],
            'student' => [
                'name' => 'Student',
                'group_code' => '1250',
                'description' => 'View published learning materials, own enrollment, and own classes only.',
                'permissions' => [['key' => 'learning.course.view', 'effect' => 'allow'], ['key' => 'learning.enrollment.own.view', 'effect' => 'allow'], ['key' => 'learning.class.own.view', 'effect' => 'allow']],
            ],
            'teacher' => [
                'name' => 'Teacher',
                'group_code' => '1260',
                'description' => 'View courses and manage attendance and assignments within assigned classes.',
                'permissions' => [['key' => 'learning.course.view', 'effect' => 'allow'], ['key' => 'learning.class.assigned.view', 'effect' => 'allow'], ['key' => 'learning.attendance.manage', 'effect' => 'allow'], ['key' => 'learning.assignment.manage', 'effect' => 'allow']],
            ],
            'subscriber' => [
                'name' => 'Subscriber',
                'group_code' => '1270',
                'description' => 'Access own account profile and own order history only.',
                'permissions' => [['key' => 'account.profile.view', 'effect' => 'allow'], ['key' => 'orders.own.view', 'effect' => 'allow']],
            ],
            'general-site-member' => [
                'name' => 'General Site Member',
                'group_code' => '1300',
                'description' => 'Access own account profile and own order history only where the site exposes orders; never grants access to another member’s records.',
                'permissions' => [['key' => 'account.profile.view', 'effect' => 'allow'], ['key' => 'orders.own.view', 'effect' => 'allow']],
            ],
            'guest' => [
                'name' => 'Guest Member',
                'group_code' => '1280',
                'description' => 'View public product information only.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow']],
            ],
            'class-manager' => [
                'name' => 'Class Scheduling and Management',
                'group_code' => '1290',
                'description' => 'Manage class schedules, enrollments, and attendance; scope must be limited to assigned courses/classes.',
                'permissions' => [['key' => 'learning.course.view', 'effect' => 'allow'], ['key' => 'learning.class.view', 'effect' => 'allow'], ['key' => 'learning.class.manage', 'effect' => 'allow'], ['key' => 'learning.enrollment.manage', 'effect' => 'allow'], ['key' => 'learning.attendance.view', 'effect' => 'allow'], ['key' => 'learning.attendance.manage', 'effect' => 'allow']],
            ],
        ];
    }

    /** @return list<array{code: string, group_code: string, name: string, kind: string, assignable: bool, provisioning: string, authority_source: string}> */
    public function systemProfiles(): array
    {
        return [
            [
                'code' => 'owner',
                'group_code' => '1000',
                'name' => 'Owner',
                'kind' => 'system_authority',
                'assignable' => false,
                'provisioning' => 'site_creation_only',
                'authority_source' => 'identity_site_owner.user_id',
            ],
            [
                'code' => 'super-admin',
                'group_code' => '1010',
                'name' => 'Super Admin',
                'kind' => 'system_authority',
                'assignable' => true,
                'provisioning' => 'owner_approval_required',
                'authority_source' => 'identity_super_admins',
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function index(): array
    {
        $keys = collect($this->definitions())->flatMap(
            fn (array $template): array => array_column($template['permissions'], 'key'),
        )->unique()->values()->all();
        $registered = DB::table('identity_permissions')->whereIn('key', $keys)->pluck('key')->all();
        $registeredLookup = array_fill_keys($registered, true);

        $result = [];
        foreach ($this->definitions() as $code => $template) {
            $available = array_values(array_filter(
                $template['permissions'],
                fn (array $permission): bool => isset($registeredLookup[$permission['key']]),
            ));
            $missing = array_values(array_diff(array_column($template['permissions'], 'key'), $registered));

            $result[] = [
                'code' => $code,
                'group_code' => $template['group_code'],
                'name' => $template['name'],
                'description' => $template['description'],
                'permissions' => $available,
                'missing_permissions' => $missing,
                'ready' => $missing === [],
            ];
        }

        return $result;
    }

    /** @return array{name: string, description: string, permissions: list<array{key: string, effect: string}>} */
    public function get(string $code): array
    {
        $template = $this->definitions()[$code] ?? null;
        abort_if($template === null, 404, 'Responsibility template not found.');

        $registered = DB::table('identity_permissions')
            ->whereIn('key', array_column($template['permissions'], 'key'))
            ->pluck('key')->all();
        $missing = array_diff(array_column($template['permissions'], 'key'), $registered);
        abort_if($missing !== [], 409, 'This template references permissions that are not registered.');

        return $template;
    }
}
