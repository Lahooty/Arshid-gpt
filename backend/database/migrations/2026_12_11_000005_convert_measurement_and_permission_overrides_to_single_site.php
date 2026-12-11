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
        // Preflight all collisions before changing the schema. Data from
        // different former tenants is never silently discarded or selected.
        if (Schema::hasTable('tenant_measurement_unit_profiles')
            && Schema::hasTable('site_measurement_unit_profiles')) {
            throw new RuntimeException(
                'Both legacy and single-installation measurement profile tables exist. '
                .'Reconcile the schema explicitly; no records were changed.',
            );
        }

        if (Schema::hasTable('tenant_measurement_unit_profiles')) {
            $count = DB::table('tenant_measurement_unit_profiles')->count();
            if ($count > 1) {
                throw new RuntimeException(
                    "Cannot convert measurement unit profiles: {$count} rows exist. "
                    .'No records were deleted. Reconcile the profiles explicitly.',
                );
            }
        }

        if (Schema::hasTable('identity_user_permission_overrides')
            && Schema::hasColumn('identity_user_permission_overrides', 'tenant_id')) {
            $duplicate = DB::table('identity_user_permission_overrides')
                ->select(['user_id', 'permission_id'])
                ->groupBy(['user_id', 'permission_id'])
                ->havingRaw('COUNT(*) > 1')
                ->first();

            if ($duplicate !== null) {
                throw new RuntimeException(
                    'Cannot remove permission override tenant scope: duplicate user/permission overrides exist. '
                    .'No override or audit row was deleted. Reconcile conflicting allow/deny effects explicitly.',
                );
            }
        }

        if (Schema::hasTable('tenant_measurement_unit_profiles')) {
            if (Schema::hasColumn('tenant_measurement_unit_profiles', 'tenant_id')) {
                Schema::table('tenant_measurement_unit_profiles', function (Blueprint $table): void {
                    $table->dropUnique('tenant_measurement_unit_profiles_tenant_id_unique');
                    $table->dropIndex('tenant_measurement_unit_profiles_tenant_id_country_code_index');
                    $table->dropColumn('tenant_id');
                });
            }

            Schema::rename('tenant_measurement_unit_profiles', 'site_measurement_unit_profiles');
        }

        if (Schema::hasTable('identity_user_permission_overrides')
            && Schema::hasColumn('identity_user_permission_overrides', 'tenant_id')) {
            Schema::table('identity_user_permission_overrides', function (Blueprint $table): void {
                $table->dropUnique('identity_user_permission_overrides_tenant_id_user_id_permission_id_unique');
                $table->dropColumn('tenant_id');
                $table->unique(['user_id', 'permission_id']);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Single-installation measurement and permission data cannot be safely returned to tenant scope automatically.',
        );
    }
};
