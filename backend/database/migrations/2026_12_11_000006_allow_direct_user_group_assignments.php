<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_user_groups')
            || ! Schema::hasColumn('identity_user_groups', 'user_id')
            || ! Schema::hasColumn('identity_user_groups', 'membership_id')) {
            return;
        }

        Schema::table('identity_user_groups', function (Blueprint $table): void {
            $table->unsignedBigInteger('membership_id')->nullable()->change();
            $table->unique(['user_id', 'group_id']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('identity_user_groups')) {
            Schema::table('identity_user_groups', function (Blueprint $table): void {
                $table->dropUnique('identity_user_groups_user_id_group_id_unique');
            });
        }
    }
};
