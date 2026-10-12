<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_folders', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('tenant_id', 64)->index();
            $table->string('library_type', 16);
            $table->unsignedBigInteger('owner_user_id')->nullable()->index();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 180);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->foreign('parent_id')->references('id')->on('media_folders')->nullOnDelete();
            $table->index(['tenant_id', 'library_type', 'owner_user_id', 'parent_id', 'sort_order'], 'media_folders_tree_idx');
        });

        Schema::create('media_assets', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('tenant_id', 64)->index();
            $table->string('library_type', 16);
            $table->unsignedBigInteger('owner_user_id')->nullable()->index();
            $table->foreignId('folder_id')->nullable()->constrained('media_folders')->nullOnDelete();
            $table->unsignedBigInteger('created_by')->index();
            $table->string('original_filename', 255);
            $table->string('disk', 64)->default('media-site');
            $table->string('storage_path', 1024);
            $table->string('mime_type', 127);
            $table->string('extension', 16)->nullable();
            $table->unsignedBigInteger('file_size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->char('checksum_sha256', 64)->index();
            $table->text('alt_override')->nullable();
            $table->text('alt_fallback_title')->nullable();
            $table->jsonb('metadata')->default('{}');
            $table->unsignedInteger('current_version')->default(1);
            $table->string('processing_status', 24)->default('pending');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'library_type', 'owner_user_id', 'folder_id', 'created_at'], 'media_assets_library_idx');
            $table->index(['tenant_id', 'mime_type', 'created_at'], 'media_assets_mime_idx');
            $table->index(['tenant_id', 'original_filename'], 'media_assets_filename_idx');
            $table->unique(['tenant_id', 'library_type', 'storage_path'], 'media_assets_storage_unique');
        });

        Schema::create('media_asset_versions', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('disk', 64);
            $table->string('storage_path', 1024);
            $table->char('checksum_sha256', 64);
            $table->unsignedBigInteger('file_size');
            $table->unsignedBigInteger('created_by');
            $table->jsonb('change_summary')->default('{}');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['media_asset_id', 'version']);
            $table->index(['media_asset_id', 'created_at']);
        });

        Schema::create('media_derivatives', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->unsignedInteger('asset_version');
            $table->string('variant', 32);
            $table->string('disk', 64);
            $table->string('storage_path', 1024);
            $table->string('mime_type', 127);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->char('checksum_sha256', 64)->nullable();
            $table->foreignId('watermark_profile_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['media_asset_id', 'asset_version', 'variant'], 'media_derivative_variant_unique');
            $table->index(['media_asset_id', 'asset_version']);
        });

        Schema::create('media_watermark_profiles', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('tenant_id', 64)->index();
            $table->string('scope_type', 16)->default('site');
            $table->unsignedBigInteger('scope_id')->nullable();
            $table->string('name', 160);
            $table->string('watermark_type', 16)->default('text');
            $table->string('level', 24)->default('light');
            $table->text('text_content')->nullable();
            $table->string('logo_disk', 64)->nullable();
            $table->string('logo_path', 1024)->nullable();
            $table->unsignedTinyInteger('opacity')->default(35);
            $table->unsignedSmallInteger('size_percent')->default(18);
            $table->unsignedSmallInteger('margin_px')->default(24);
            $table->smallInteger('rotation_degrees')->default(0);
            $table->string('position_strategy', 24)->default('bottom-right');
            $table->jsonb('variants')->default('["thumbnail","medium","large"]');
            $table->boolean('enabled')->default(false);
            $table->boolean('is_default')->default(false);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'scope_type', 'scope_id', 'enabled'], 'media_watermark_scope_idx');
        });

        Schema::table('media_derivatives', function (Blueprint $table): void {\n            $table->foreign('watermark_profile_id')->references('id')->on('media_watermark_profiles')->nullOnDelete();\n        });\n\n        Schema::create('media_audit_logs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('tenant_id', 64)->index();
            $table->string('library_type', 16);
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->unsignedBigInteger('asset_id')->nullable()->index();
            $table->unsignedBigInteger('folder_id')->nullable()->index();
            $table->string('action', 64);
            $table->jsonb('details')->default('{}');
            $table->string('request_id', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_audit_logs');
        Schema::dropIfExists('media_watermark_profiles');
        Schema::dropIfExists('media_derivatives');
        Schema::dropIfExists('media_asset_versions');
        Schema::dropIfExists('media_assets');
        Schema::dropIfExists('media_folders');
    }
};
