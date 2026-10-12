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
            $table->unsignedBigInteger('avatar_media_asset_id')->nullable()->index();
            $table->unsignedBigInteger('cover_media_asset_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['avatar_media_asset_id']);
            $table->dropIndex(['cover_media_asset_id']);
            $table->dropColumn(['avatar_media_asset_id', 'cover_media_asset_id']);
        });
    }
};
