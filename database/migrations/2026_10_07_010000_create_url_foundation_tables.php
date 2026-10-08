<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('url_identities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64);
            $table->ulid('public_id')->unique();
            $table->string('content_type', 100);
            $table->string('content_id', 191);
            $table->string('slug', 191);
            $table->string('canonical_path', 512);
            $table->boolean('is_indexable')->default(true);
            $table->timestampTz('last_modified_at')->nullable();
            $table->string('seo_title', 255)->nullable();
            $table->text('meta_description')->nullable();
            $table->string('robots', 255)->nullable();
            $table->string('og_title', 255)->nullable();
            $table->text('og_description')->nullable();
            $table->json('schema_json')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'content_type', 'content_id']);
            $table->unique(['tenant_id', 'canonical_path']);
            $table->index(['tenant_id', 'content_type', 'public_id']);
            $table->index(['tenant_id', 'is_indexable', 'content_type']);
        });

        Schema::create('url_redirects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64);
            $table->string('source_path', 512);
            $table->string('destination_path', 512);
            $table->unsignedSmallInteger('status_code')->default(301);
            $table->uuid('url_identity_id')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'source_path']);
            $table->index(['tenant_id', 'url_identity_id']);
        });

        Schema::create('short_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id', 64);
            $table->string('code', 32);
            $table->uuid('url_identity_id');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'url_identity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_links');
        Schema::dropIfExists('url_redirects');
        Schema::dropIfExists('url_identities');
    }
};
