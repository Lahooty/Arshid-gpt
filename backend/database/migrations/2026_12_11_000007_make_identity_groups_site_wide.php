<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_groups') || ! Schema::hasColumn('identity_groups', 'tenant_id')) {
            return;
        }

        Schema::table('identity_groups', function (Blueprint $table): void {
            $table->dropUnique('identity_groups_tenant_id_name_unique');
            $table->dropColumn('tenant_id');
            $table->index('name', 'identity_groups_name_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('identity_groups') || Schema::hasColumn('identity_groups', 'tenant_id')) {
            return;
        }

        Schema::table('identity_groups', function (Blueprint $table): void {
            $table->dropIndex('identity_groups_name_index');
            $table->string('tenant_id', 100)->default('legacy-site');
            $table->unique(['tenant_id', 'name']);
        });
    }
};
