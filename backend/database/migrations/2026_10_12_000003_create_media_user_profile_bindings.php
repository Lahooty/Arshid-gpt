<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_user_profile_bindings', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('tenant_id', 64);
            $table->unsignedBigInteger('user_id');
            $table->string('kind', 16);
            $table->foreignId('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id', 'kind'], 'media_user_profile_binding_unique');
            $table->index(['tenant_id', 'media_asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_user_profile_bindings');
    }
};
