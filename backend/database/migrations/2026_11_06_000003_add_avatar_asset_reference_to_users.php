<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Cross-context reference: Asset validates ownership and readiness through its application contract.
            $table->unsignedBigInteger('avatar_asset_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['avatar_asset_id']);
            $table->dropColumn('avatar_asset_id');
        });
    }
};
