<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['site_media.assets', 'view', 'site_media.assets.view'],
        ['site_media.assets', 'create', 'site_media.assets.create'],
        ['site_media.assets', 'update', 'site_media.assets.update'],
        ['site_media.assets', 'delete', 'site_media.assets.delete'],
        ['site_media.assets', 'restore', 'site_media.assets.restore'],
        ['site_media.assets', 'manage', 'site_media.assets.manage'],
        ['site_media.folders', 'view', 'site_media.folders.view'],
        ['site_media.folders', 'manage', 'site_media.folders.manage'],
        ['site_media.watermarks', 'view', 'site_media.watermarks.view'],
        ['site_media.watermarks', 'manage', 'site_media.watermarks.manage'],
        ['user_media.assets', 'view', 'user_media.assets.view'],
        ['user_media.assets', 'create', 'user_media.assets.create'],
        ['user_media.assets', 'update', 'user_media.assets.update'],
        ['user_media.assets', 'delete', 'user_media.assets.delete'],
        ['user_media.assets', 'restore', 'user_media.assets.restore'],
        ['user_media.assets', 'manage', 'user_media.assets.manage'],
        ['user_media.folders', 'view', 'user_media.folders.view'],
        ['user_media.folders', 'manage', 'user_media.folders.manage'],
        ['user_media.watermarks', 'view', 'user_media.watermarks.view'],
        ['user_media.watermarks', 'manage', 'user_media.watermarks.manage'],
    ];

    public function up(): void
    {
        Schema::create('site_media_folders', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('parent_id')->nullable()->constrained('site_media_folders')->nullOnDelete();
            $table->string('name', 160);
            $table->string('slug', 180);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'parent_id', 'slug'], 'site_media_folder_parent_slug_unique');
            $table->index(['tenant_id', 'parent_id', 'sort_order']);
        });

        Schema::create('site_media_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('folder_id')->nullable()->constrained('site_media_folders')->nullOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('original_name', 255);
            $table->string('mime_type', 127);
            $table->string('extension', 16)->nullable();
            $table->unsignedBigInteger('byte_size');
            $table->char('checksum_sha256', 64)->index();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->string('storage_disk', 64)->default('local');
            $table->string('original_path', 1024);
            $table->string('processing_status', 24)->default('pending')->index();
            $table->jsonb('metadata')->default('{}');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'folder_id', 'created_at']);
            $table->index(['tenant_id', 'mime_type', 'created_at']);
        });

        Schema::create('site_media_asset_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('asset_id')->constrained('site_media_assets')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('storage_disk', 64)->default('local');
            $table->string('original_path', 1024);
            $table->char('checksum_sha256', 64);
            $table->unsignedBigInteger('byte_size');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['tenant_id', 'asset_id', 'version_number']);
        });

        Schema::create('site_media_derivatives', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('asset_id')->constrained('site_media_assets')->cascadeOnDelete();
            $table->foreignId('version_id')->nullable()->constrained('site_media_asset_versions')->nullOnDelete();
            $table->string('variant', 64);
            $table->string('mime_type', 127);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('storage_disk', 64)->default('local');
            $table->string('storage_path', 1024);
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('watermark_preset_key', 100)->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['tenant_id', 'asset_id', 'variant']);
        });

        Schema::create('site_media_usages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('asset_id')->constrained('site_media_assets')->cascadeOnDelete();
            $table->string('content_type', 100);
            $table->string('content_id', 100);
            $table->string('usage_key', 100)->default('body');
            $table->text('alt_override')->nullable();
            $table->boolean('alt_override_set')->default(false);
            $table->timestamps();
            $table->index(['tenant_id', 'content_type', 'content_id']);
            $table->index(['tenant_id', 'asset_id']);
        });

        Schema::create('site_media_watermark_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('folder_id')->nullable()->constrained('site_media_folders')->nullOnDelete();
            $table->string('name', 120);
            $table->string('kind', 12);
            $table->string('level', 24);
            $table->text('text')->nullable();
            $table->foreignId('logo_asset_id')->nullable()->constrained('site_media_assets')->nullOnDelete();
            $table->jsonb('config')->default('{}');
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('config_version')->default(1);
            $table->timestamps();
            $table->index(['tenant_id', 'folder_id', 'is_default']);
        });

        Schema::create('site_media_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('site_media_assets')->nullOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('site_media_folders')->nullOnDelete();
            $table->string('action', 100);
            $table->string('request_id', 100)->nullable();
            $table->jsonb('metadata')->default('{}');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['tenant_id', 'action', 'created_at']);
        });

        Schema::create('user_media_folders', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('user_media_folders')->nullOnDelete();
            $table->string('name', 160);
            $table->string('slug', 180);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'owner_user_id', 'parent_id', 'slug'], 'user_media_folder_parent_slug_unique');
            $table->index(['tenant_id', 'owner_user_id', 'parent_id', 'sort_order']);
        });

        Schema::create('user_media_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('folder_id')->nullable()->constrained('user_media_folders')->nullOnDelete();
            $table->string('original_name', 255);
            $table->string('mime_type', 127);
            $table->string('extension', 16)->nullable();
            $table->unsignedBigInteger('byte_size');
            $table->char('checksum_sha256', 64)->index();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('storage_disk', 64)->default('local');
            $table->string('original_path', 1024);
            $table->string('processing_status', 24)->default('pending')->index();
            $table->jsonb('metadata')->default('{}');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'owner_user_id', 'folder_id', 'created_at']);
            $table->index(['tenant_id', 'owner_user_id', 'mime_type', 'created_at']);
        });

        Schema::create('user_media_asset_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('user_media_assets')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('storage_disk', 64)->default('local');
            $table->string('original_path', 1024);
            $table->char('checksum_sha256', 64);
            $table->unsignedBigInteger('byte_size');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['tenant_id', 'owner_user_id', 'asset_id', 'version_number'], 'user_media_version_unique');
        });

        Schema::create('user_media_derivatives', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('user_media_assets')->cascadeOnDelete();
            $table->foreignId('version_id')->nullable()->constrained('user_media_asset_versions')->nullOnDelete();
            $table->string('variant', 64);
            $table->string('mime_type', 127);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('storage_disk', 64)->default('local');
            $table->string('storage_path', 1024);
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('watermark_preset_key', 100)->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['tenant_id', 'owner_user_id', 'asset_id', 'variant'], 'user_media_derivative_lookup');
        });

        Schema::create('user_media_watermark_presets', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('kind', 12);
            $table->string('level', 24);
            $table->text('text')->nullable();
            $table->foreignId('logo_asset_id')->nullable()->constrained('user_media_assets')->nullOnDelete();
            $table->jsonb('config')->default('{}');
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('config_version')->default(1);
            $table->timestamps();
            $table->index(['tenant_id', 'owner_user_id', 'is_default']);
        });

        Schema::create('user_media_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('user_media_assets')->nullOnDelete();
            $table->string('action', 100);
            $table->string('request_id', 100)->nullable();
            $table->jsonb('metadata')->default('{}');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['tenant_id', 'owner_user_id', 'action', 'created_at'], 'user_media_audit_lookup');
        });

        foreach (self::PERMISSIONS as [$resource, $action, $key]) {
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                ['resource' => $resource, 'action' => $action, 'updated_at' => now(), 'created_at' => now()],
            );
        }
    }

    public function down(): void
    {
        DB::table('identity_permissions')->whereIn('key', array_column(self::PERMISSIONS, 2))->delete();

        foreach ([
            'user_media_audit_events',
            'user_media_watermark_presets',
            'user_media_derivatives',
            'user_media_asset_versions',
            'user_media_assets',
            'user_media_folders',
            'site_media_audit_events',
            'site_media_watermark_presets',
            'site_media_usages',
            'site_media_derivatives',
            'site_media_asset_versions',
            'site_media_assets',
            'site_media_folders',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
