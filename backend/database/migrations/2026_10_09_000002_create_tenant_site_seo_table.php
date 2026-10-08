<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_site_seo', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id')->unique();
            $table->string('default_title');
            $table->string('title_template')->nullable();
            $table->text('default_description')->nullable();
            $table->boolean('indexable')->default(true);
            $table->boolean('follow_links')->default(true);
            $table->string('canonical_base_url')->nullable();
            $table->string('social_image_url')->nullable();
            $table->string('twitter_card')->default('summary_large_image');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_site_seo');
    }
};
