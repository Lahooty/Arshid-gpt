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
        if (Schema::hasTable('tenant_measurement_unit_profiles')) {
            DB::table('tenant_measurement_unit_profiles')
                ->whereNotIn('id', function ($query): void {
                    $query->from('tenant_measurement_unit_profiles')->selectRaw('MAX(id)');
                })->delete();
            DB::table('tenant_measurement_unit_profiles')->where('id', '<>', 1)->update(['id' => 1]);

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
            DB::table('identity_user_permission_overrides')
                ->orderByDesc('id')
                ->get()
                ->each(function (object $row): void {
                    $duplicate = DB::table('identity_user_permission_overrides')
                        ->where('user_id', $row->user_id)
                        ->where('permission_id', $row->permission_id)
                        ->where('id', '>', $row->id)
                        ->exists();
                    if ($duplicate) {
                        DB::table('identity_user_permission_overrides')->where('id', $row->id)->delete();
                    }
                });

            Schema::table('identity_user_permission_overrides', function (Blueprint $table): void {
                $table->dropUnique('identity_user_permission_overrides_tenant_id_user_id_permission_id_unique');
                $table->dropColumn('tenant_id');
                $table->unique(['user_id', 'permission_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('site_measurement_unit_profiles')) {
            Schema::rename('site_measurement_unit_profiles', 'tenant_measurement_unit_profiles');
            Schema::table('tenant_measurement_unit_profiles', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->unique();
                $table->index(['tenant_id', 'country_code']);
            });
        }

        if (Schema::hasTable('identity_user_permission_overrides')
            && ! Schema::hasColumn('identity_user_permission_overrides', 'tenant_id')) {
            Schema::table('identity_user_permission_overrides', function (Blueprint $table): void {
                $table->dropUnique('identity_user_permission_overrides_user_id_permission_id_unique');
                $table->string('tenant_id', 100)->default('legacy-site');
                $table->unique(['tenant_id', 'user_id', 'permission_id']);
            });
        }
    }
};
