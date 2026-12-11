<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('identity_code_catalog', function (Blueprint $table): void {
            $table->id();
            $table->string('namespace', 40);
            $table->string('code', 100);
            $table->string('label', 160);
            $table->string('category', 60);
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->boolean('is_system')->default(true);
            $table->boolean('is_assignable')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['namespace', 'code']);
            $table->index(['namespace', 'status']);
            $table->index(['category', 'status']);
        });

        $now = now();
        $groups = [
            ['1000', 'Owner', 'system_authority', 'Immutable site owner; provisioned only at site creation.', 'protected', false],
            ['1010', 'Super Admin', 'system_authority', 'Owner-approved site-wide authority; never overrides Owner-only controls.', 'active', true],
            ['1020', 'Sales', 'business_group', 'Sales and order creation.', 'active', true],
            ['1030', 'Finance', 'business_group', 'Financial records and invoice operations.', 'active', true],
            ['1040', 'Inventory', 'business_group', 'Inventory operations.', 'active', true],
            ['1050', 'Logistics', 'business_group', 'Shipment preparation and dispatch.', 'active', true],
            ['1060', 'Writer', 'business_group', 'Product and editorial content writing.', 'active', true],
            ['1070', 'Senior Writer / Content Manager', 'business_group', 'Editorial review and approved publishing.', 'active', true],
            ['1080', 'SEO', 'business_group', 'Search optimization operations.', 'active', true],
            ['1090', 'Senior Manager', 'business_group', 'Coordination of assigned teams.', 'active', true],
            ['1100', 'Executive Manager', 'business_group', 'Site-level operational oversight.', 'active', true],
            ['1110', 'Product and Catalog Manager', 'business_group', 'Product catalog management.', 'active', true],
            ['1120', 'Data Entry', 'business_group', 'Routine data entry.', 'active', true],
            ['1130', 'Customer Support', 'business_group', 'Customer support operations.', 'active', true],
            ['1140', 'Order Manager', 'business_group', 'Order lifecycle management.', 'active', true],
            ['1150', 'Procurement', 'business_group', 'Supplier and purchase-order operations.', 'active', true],
            ['1160', 'Marketing', 'business_group', 'Marketing campaign operations.', 'active', true],
            ['1170', 'Site and Page Designer', 'business_group', 'Structured site page and media editing.', 'active', true],
            ['1180', 'Developer', 'business_group', 'Registered integration and development operations.', 'active', true],
            ['1190', 'Site Manager', 'business_group', 'Ordinary site settings and member-access review.', 'active', true],
            ['1200', 'Human Resources', 'business_group', 'Member lifecycle and invitation operations.', 'active', true],
            ['1210', 'Quality Control', 'business_group', 'Product and order quality checks.', 'active', true],
            ['1220', 'Analyst and Reporting', 'business_group', 'Analytics and operational reporting.', 'active', true],
            ['1230', 'Auditor', 'business_group', 'Read-only audit and report review.', 'active', true],
            ['1240', 'Integration Manager', 'business_group', 'Registered integration management.', 'active', true],
            ['1250', 'Student', 'education_group', 'Own enrollment and learning materials.', 'active', true],
            ['1260', 'Teacher', 'education_group', 'Teaching in assigned classes.', 'active', true],
            ['1270', 'Subscriber', 'customer_group', 'Own account and order history.', 'active', true],
            ['1280', 'Guest', 'customer_group', 'Public product information access.', 'active', true],
            ['1290', 'Reserved — Unassigned', 'reserved_code', 'Intentionally reserved; do not assign until its business meaning is approved.', 'reserved', false],
            ['1300', 'Class Scheduling and Management', 'education_group', 'Class schedules, enrollments, and attendance.', 'active', true],
        ];

        foreach ($groups as [$code, $label, $category, $description, $status, $assignable]) {
            DB::table('identity_code_catalog')->insert([
                'namespace' => 'group',
                'code' => $code,
                'label' => $label,
                'category' => $category,
                'description' => $description,
                'status' => $status,
                'is_system' => true,
                'is_assignable' => $assignable,
                'metadata' => json_encode(['pattern' => '4-digit numeric code', 'source' => 'GroupCode'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $templates = [
            ['content-writer', 'Content Writer', '1060'],
            ['senior-content-writer', 'Senior Writer / Content Manager', '1070'],
            ['seo-specialist', 'SEO Specialist', '1080'],
            ['content-publisher', 'Content Publisher', null],
            ['sales', 'Sales', '1020'],
            ['finance', 'Finance', '1030'],
            ['inventory-operator', 'Inventory Operator', '1040'],
            ['warehouse-manager', 'Warehouse Manager', null],
            ['logistics-coordinator', 'Logistics Coordinator', '1050'],
            ['customer-support', 'Customer Support', '1130'],
            ['order-manager', 'Order Manager', '1140'],
            ['refund-reviewer', 'Refund Reviewer', null],
            ['procurement', 'Procurement', '1150'],
            ['marketing', 'Marketing', '1160'],
            ['product-catalog-manager', 'Product and Catalog Manager', '1110'],
            ['data-entry', 'Data Entry', '1120'],
            ['site-page-designer', 'Site and Page Designer', '1170'],
            ['developer', 'Developer', '1180'],
            ['senior-manager', 'Senior Manager', '1090'],
            ['executive-manager', 'Executive Manager', '1100'],
            ['site-manager', 'Site Manager', '1190'],
            ['human-resources', 'Human Resources', '1200'],
            ['quality-control', 'Quality Control', '1210'],
            ['analyst-reporting', 'Analyst and Reporting', '1220'],
            ['auditor', 'Auditor', '1230'],
            ['integration-manager', 'Integration Manager', '1240'],
            ['student', 'Student', '1250'],
            ['teacher', 'Teacher', '1260'],
            ['subscriber', 'Subscriber', '1270'],
            ['guest', 'Guest Member', '1280'],
            ['class-manager', 'Class Scheduling and Management', '1300'],
        ];

        foreach ($templates as [$code, $label, $groupCode]) {
            DB::table('identity_code_catalog')->insert([
                'namespace' => 'responsibility_template',
                'code' => $code,
                'label' => $label,
                'category' => 'responsibility_template',
                'description' => 'Stable built-in responsibility template identifier.',
                'status' => 'active',
                'is_system' => true,
                'is_assignable' => true,
                'metadata' => json_encode([
                    'group_code' => $groupCode,
                    'group_mapping' => $groupCode === null ? 'none; work-specific template' : 'mapped to group code',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_code_catalog');
    }
};
