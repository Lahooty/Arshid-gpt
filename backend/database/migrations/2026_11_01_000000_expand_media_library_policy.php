<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_media_assets', function (Blueprint $table): void {
            $table->string('upload_key', 80)->nullable()->after('processing_status');
            $table->unique(['tenant_id', 'upload_key'], 'site_media_upload_key_unique');
        });

        Schema::table('user_media_assets', function (Blueprint $table): void {
            $table->string('upload_key', 80)->nullable()->after('processing_status');
            $table->unique(['tenant_id', 'owner_user_id', 'upload_key'], 'user_media_upload_key_unique');
        });

        Schema::table('site_media_folders', function (Blueprint $table): void {
            $table->string('context_type', 32)->nullable();
            $table->string('context_id', 100)->nullable();
            $table->boolean('is_system')->default(false);
            $table->index(['tenant_id', 'context_type', 'context_id'], 'site_media_folder_context_idx');
        });

        Schema::table('user_media_folders', function (Blueprint $table): void {
            $table->string('context_type', 32)->nullable();
            $table->string('context_id', 100)->nullable();
            $table->boolean('is_system')->default(false);
            $table->index(['tenant_id', 'owner_user_id', 'context_type', 'context_id'], 'user_media_folder_context_idx');
        });

        Schema::create('media_library_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100)->unique();
            $table->unsignedBigInteger('max_file_bytes')->default(10485760);
            $table->unsignedBigInteger('max_avatar_bytes')->default(2097152);
            $table->unsignedInteger('max_image_width')->default(6000);
            $table->unsignedInteger('max_image_height')->default(6000);
            $table->unsignedTinyInteger('webp_quality')->default(82);
            $table->unsignedBigInteger('storage_quota_bytes')->default(1073741824);
            $table->jsonb('allowed_mimes')->default('[]');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_library_settings');

        Schema::table('user_media_folders', function (Blueprint $table): void {
            $table->dropIndex('user_media_folder_context_idx');
            $table->dropColumn(['context_type', 'context_id', 'is_system']);
        });

        Schema::table('site_media_folders', function (Blueprint $table): void {
            $table->dropIndex('site_media_folder_context_idx');
            $table->dropColumn(['context_type', 'context_id', 'is_system']);
        });

        Schema::table('user_media_assets', function (Blueprint $table): void {
            $table->dropUnique('user_media_upload_key_unique');
            $table->dropColumn('upload_key');
        });

        Schema::table('site_media_assets', function (Blueprint $table): void {
            $table->dropUnique('site_media_upload_key_unique');
            $table->dropColumn('upload_key');
        });
    }
};
