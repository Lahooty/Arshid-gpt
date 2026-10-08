<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_url_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->string('homepage_path', 512)->default('/');
            $table->json('patterns_json');
            $table->string('trailing_slash_policy', 20)->default('never');
            $table->boolean('lowercase_slugs')->default(true);
            $table->boolean('redirect_on_slug_change')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_url_settings');
    }
};

