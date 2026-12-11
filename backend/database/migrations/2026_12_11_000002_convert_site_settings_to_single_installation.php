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
        $legacyTables = ['tenant_site_profiles', 'tenant_site_countries', 'tenant_settings'];
        foreach ($legacyTables as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }

            DB::table($tableName)->whereNotIn('id', function ($query) use ($tableName): void {
                $query->from($tableName)->selectRaw('MAX(id)');
            })->delete();
            DB::table($tableName)->where('id', '<>', 1)->update(['id' => 1]);
        }

        if (Schema::hasColumn('tenant_site_profiles', 'tenant_id')) {
            Schema::table('tenant_site_profiles', function (Blueprint $table): void {
                $table->dropUnique('tenant_site_profiles_tenant_id_unique');
                $table->dropIndex('tenant_site_profiles_tenant_id_site_type_index');
                $table->dropColumn('tenant_id');
            });
        }

        if (Schema::hasColumn('tenant_site_countries', 'tenant_id')) {
            Schema::table('tenant_site_countries', function (Blueprint $table): void {
                $table->dropUnique('tenant_site_countries_tenant_id_unique');
                $table->dropColumn('tenant_id');
            });
        }

        if (Schema::hasColumn('tenant_settings', 'tenant_id')) {
            Schema::table('tenant_settings', function (Blueprint $table): void {
                $table->dropUnique('tenant_settings_tenant_id_unique');
                $table->dropColumn('tenant_id');
            });
        }

        if (Schema::hasColumn('identity_site_type_migrations', 'tenant_id')) {
            Schema::table('identity_site_type_migrations', function (Blueprint $table): void {
                $table->dropIndex('identity_site_type_migrations_tenant_id_index');
                $table->dropColumn('tenant_id');
            });
        }

        Schema::rename('tenant_site_profiles', 'site_profiles');
        Schema::rename('tenant_site_countries', 'site_countries');
        Schema::rename('tenant_settings', 'site_settings');
    }

    public function down(): void
    {
        if (Schema::hasTable('site_profiles')) {
            Schema::rename('site_profiles', 'tenant_site_profiles');
            Schema::table('tenant_site_profiles', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->unique();
                $table->index(['tenant_id', 'site_type']);
            });
        }

        if (Schema::hasTable('site_countries')) {
            Schema::rename('site_countries', 'tenant_site_countries');
            Schema::table('tenant_site_countries', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->unique();
            });
        }

        if (Schema::hasTable('site_settings')) {
            Schema::rename('site_settings', 'tenant_settings');
            Schema::table('tenant_settings', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->unique();
            });
        }

        if (Schema::hasTable('identity_site_type_migrations') && ! Schema::hasColumn('identity_site_type_migrations', 'tenant_id')) {
            Schema::table('identity_site_type_migrations', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->index();
            });
        }
    }
};
