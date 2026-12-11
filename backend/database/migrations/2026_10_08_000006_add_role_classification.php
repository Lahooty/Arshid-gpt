<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('identity_roles', function (Blueprint $table): void {
            $table->string('code', 64)->nullable()->after('name');
            $table->string('role_class', 20)->default('custom')->after('code');
            $table->unsignedInteger('level')->default(0)->after('role_class');
            $table->boolean('is_system')->default(false)->after('level');
            $table->boolean('grants_all_permissions')->default(false)->after('is_system');
            $table->unique('code');
            $table->index('level');
        });
    }

    public function down(): void
    {
        Schema::table('identity_roles', function (Blueprint $table): void {
            $table->dropIndex(['level']);
            $table->dropUnique(['code']);
            $table->dropColumn([
                'code',
                'role_class',
                'level',
                'is_system',
                'grants_all_permissions',
            ]);
        });
    }
};
