<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_site_sitemaps', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tenant_id')->unique();
            $table->boolean('enabled')->default(true);
            $table->boolean('include_pages')->default(true);
            $table->boolean('include_posts')->default(true);
            $table->boolean('include_products')->default(true);
            $table->boolean('include_taxonomies')->default(true);
            $table->boolean('include_media')->default(false);
            $table->unsignedInteger('max_urls_per_file')->default(50000);
            $table->string('change_frequency')->default('weekly');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_site_sitemaps');
    }
};
