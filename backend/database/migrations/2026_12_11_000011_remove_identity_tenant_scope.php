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
        // Preflight both tables before changing either. Existing rows are retained.
        if (Schema::hasTable('identity_settings') && Schema::hasColumn('identity_settings', 'tenant_id')) {
            $duplicateSetting = DB::table('identity_settings')
                ->select('key')->groupBy('key')->havingRaw('COUNT(*) > 1')->first();
            if ($duplicateSetting !== null) {
                throw new RuntimeException('Cannot make identity_settings installation-wide: duplicate setting keys exist. No rows were changed.');
            }
        }

        if (Schema::hasTable('identity_otp_gateways') && Schema::hasColumn('identity_otp_gateways', 'tenant_id')) {
            $duplicateGateway = DB::table('identity_otp_gateways')
                ->select('name')->groupBy('name')->havingRaw('COUNT(*) > 1')->first();
            if ($duplicateGateway !== null) {
                throw new RuntimeException('Cannot make identity_otp_gateways installation-wide: duplicate gateway names exist. No rows were changed.');
            }
        }

        if (Schema::hasTable('identity_settings') && Schema::hasColumn('identity_settings', 'tenant_id')) {
            Schema::table('identity_settings', function (Blueprint $table): void {
                $table->dropUnique(['tenant_id', 'key']);
                $table->dropColumn('tenant_id');
                $table->unique('key');
            });
        }

        if (Schema::hasTable('identity_otp_gateways') && Schema::hasColumn('identity_otp_gateways', 'tenant_id')) {
            Schema::table('identity_otp_gateways', function (Blueprint $table): void {
                $table->dropUnique(['tenant_id', 'name']);
                $table->dropIndex(['tenant_id', 'status']);
                $table->dropColumn('tenant_id');
                $table->unique('name');
                $table->index('status');
            });
        }
    }

    public function down(): void
    {
        // Restore compatibility columns without deleting installation data.
        if (Schema::hasTable('identity_settings') && ! Schema::hasColumn('identity_settings', 'tenant_id')) {
            Schema::table('identity_settings', function (Blueprint $table): void {
                $table->dropUnique(['key']);
                $table->string('tenant_id', 100)->default('primary');
                $table->unique(['tenant_id', 'key']);
            });
        }

        if (Schema::hasTable('identity_otp_gateways') && ! Schema::hasColumn('tenant_id')) {
            Schema::table('identity_otp_gateways', function (Blueprint $table): void {
                $table->dropUnique(['name']);
                $table->dropIndex(['status']);
                $table->string('tenant_id', 100)->default('primary');
                $table->unique(['tenant_id', 'name']);
                $table->index(['tenant_id', 'status']);
            });
        }
    }
};
