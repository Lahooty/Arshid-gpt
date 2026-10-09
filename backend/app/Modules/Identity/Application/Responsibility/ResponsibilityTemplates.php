<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Responsibility;

use Illuminate\Support\Facades\DB;

final class ResponsibilityTemplates
{
    /** @return array<string, array{name: string, description: string, permissions: list<array{key: string, effect: string}>}> */
    private function definitions(): array
    {
        return [
            'content-writer' => [
                'name' => 'Content Writer',
                'description' => 'Create and update product content; publishing remains a separate capability.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.content.update', 'effect' => 'allow']],
            ],
            'seo-specialist' => [
                'name' => 'SEO Specialist',
                'description' => 'Review and update product SEO metadata.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'catalog.product.seo.update', 'effect' => 'allow']],
            ],
            'content-publisher' => [
                'name' => 'Content Publisher',
                'description' => 'Publish approved content.',
                'permissions' => [['key' => 'catalog.product.view', 'effect' => 'allow'], ['key' => 'content.publish', 'effect' => 'allow']],
            ],
            'inventory-operator' => [
                'name' => 'Inventory Operator',
                'description' => 'View inventory and record stock movements without stock-adjustment authority.',
                'permissions' => [['key' => 'inventory.stock.view', 'effect' => 'allow'], ['key' => 'inventory.stock.record', 'effect' => 'allow']],
            ],
            'logistics-coordinator' => [
                'name' => 'Logistics Coordinator',
                'description' => 'Prepare and dispatch shipments.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'logistics.shipment.prepare', 'effect' => 'allow'], ['key' => 'logistics.shipment.dispatch', 'effect' => 'allow']],
            ],
            'customer-support' => [
                'name' => 'Customer Support',
                'description' => 'View support-related customer data and reply to customers.',
                'permissions' => [['key' => 'customer.support.view', 'effect' => 'allow'], ['key' => 'customer.support.reply', 'effect' => 'allow']],
            ],
            'refund-reviewer' => [
                'name' => 'Refund Reviewer',
                'description' => 'Request and approve refunds; configure separation of duties in the relevant workflow.',
                'permissions' => [['key' => 'orders.view', 'effect' => 'allow'], ['key' => 'orders.refund.request', 'effect' => 'allow'], ['key' => 'orders.refund.approve', 'effect' => 'allow']],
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
