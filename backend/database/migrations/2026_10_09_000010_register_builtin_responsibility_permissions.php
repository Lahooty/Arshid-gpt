<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var list<string> */
    private array $permissions = [
        'catalog.product.view',
        'catalog.product.content.update',
        'catalog.product.seo.update',
        'catalog.product.create',
        'catalog.product.price.view',
        'catalog.product.price.update',
        'catalog.product.review',
        'content.publish',
        'content.review',
        'orders.view',
        'orders.create',
        'orders.update',
        'orders.discount.apply',
        'orders.refund.request',
        'orders.refund.approve',
        'orders.own.view',
        'finance.payments.view',
        'finance.invoices.view',
        'inventory.stock.view',
        'inventory.stock.record',
        'inventory.stock.adjust',
        'procurement.suppliers.view',
        'procurement.purchase_orders.manage',
        'logistics.shipment.prepare',
        'logistics.shipment.dispatch',
        'customer.support.view',
        'customer.support.reply',
        'marketing.campaigns.view',
        'marketing.campaigns.manage',
        'site.pages.view',
        'site.pages.update',
        'media.manage',
        'integrations.view',
        'integrations.manage',
        'settings.site.view',
        'settings.site.update',
        'identity.members.view',
        'identity.members.invite',
        'analytics.view',
        'reports.view',
        'audit.view',
        'learning.course.view',
        'learning.enrollment.own.view',
        'learning.class.own.view',
        'learning.class.assigned.view',
        'learning.class.view',
        'learning.class.manage',
        'learning.enrollment.manage',
        'learning.attendance.view',
        'learning.attendance.manage',
        'learning.assignment.manage',
    ];

    public function up(): void
    {
        foreach ($this->permissions as $key) {
            $separator = strrpos($key, '.');

            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                [
                    'resource' => substr($key, 0, $separator),
                    'action' => substr($key, $separator + 1),
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        foreach ($this->permissions as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');

            if ($permissionId === null) {
                continue;
            }

            $isReferenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                || DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists();

            if (! $isReferenced) {
                DB::table('identity_permissions')->where('id', $permissionId)->delete();
            }
        }
    }
};
