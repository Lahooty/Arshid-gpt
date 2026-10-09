<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('username', 64)->nullable()->unique()->after('id');
            $table->string('sid', 160)->nullable()->unique()->after('username');
            $table->char('position_code', 4)->nullable()->after('sid')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['position_code']);
            $table->dropUnique(['sid']);
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'sid', 'position_code']);
        });
    }
};
