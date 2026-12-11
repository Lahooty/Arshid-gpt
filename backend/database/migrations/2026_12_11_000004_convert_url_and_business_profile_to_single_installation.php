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
        foreach (['tenant_url_settings', 'tenant_business_profiles'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }

            DB::table($tableName)->whereNotIn('id', function ($query) use ($tableName): void {
                $query->from($tableName)->selectRaw('MAX(id)');
            })->delete();
            DB::table($tableName)->where('id', '<>', 1)->update(['id' => 1]);
        }

        if (Schema::hasColumn('tenant_url_settings', 'tenant_id')) {
            Schema::table('tenant_url_settings', function (Blueprint $table): void {
                $table->dropUnique('tenant_url_settings_tenant_id_unique');
                $table->dropColumn('tenant_id');
            });
        }

        if (Schema::hasColumn('tenant_business_profiles', 'tenant_id')) {
            Schema::table('tenant_business_profiles', function (Blueprint $table): void {
                $table->dropUnique('tenant_business_profiles_tenant_id_unique');
                $table->dropIndex('tenant_business_profiles_tenant_id_entity_type_index');
                $table->dropColumn('tenant_id');
            });
        }

        Schema::rename('tenant_url_settings', 'url_settings');
        Schema::rename('tenant_business_profiles', 'business_profiles');
    }

    public function down(): void
    {
        if (Schema::hasTable('url_settings')) {
            Schema::rename('url_settings', 'tenant_url_settings');
            Schema::table('tenant_url_settings', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->unique();
            });
        }

        if (Schema::hasTable('business_profiles')) {
            Schema::rename('business_profiles', 'tenant_business_profiles');
            Schema::table('tenant_business_profiles', function (Blueprint $table): void {
                $table->uuid('tenant_id')->default('00000000-0000-4000-8000-000000000001')->unique();
                $table->index(['tenant_id', 'entity_type']);
            });
        }
    }
};
