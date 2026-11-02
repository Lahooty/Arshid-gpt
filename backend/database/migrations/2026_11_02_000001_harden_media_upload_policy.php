<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_media_assets', function (Blueprint $table): void {
            $table->char('source_checksum_sha256', 64)->nullable()->after('checksum_sha256');
            $table->unsignedBigInteger('source_byte_size')->nullable()->after('byte_size');
            $table->index(['tenant_id', 'source_checksum_sha256'], 'site_media_source_checksum_idx');
        });

        Schema::table('user_media_assets', function (Blueprint $table): void {
            $table->char('source_checksum_sha256', 64)->nullable()->after('checksum_sha256');
            $table->unsignedBigInteger('source_byte_size')->nullable()->after('byte_size');
            $table->index(['tenant_id', 'owner_user_id', 'source_checksum_sha256'], 'user_media_source_checksum_idx');
        });

        DB::table('site_media_assets')->whereNull('source_checksum_sha256')->update([
            'source_checksum_sha256' => DB::raw('checksum_sha256'),
            'source_byte_size' => DB::raw('byte_size'),
        ]);

        DB::table('user_media_assets')->whereNull('source_checksum_sha256')->update([
            'source_checksum_sha256' => DB::raw('checksum_sha256'),
            'source_byte_size' => DB::raw('byte_size'),
        ]);

        Schema::table('media_library_settings', function (Blueprint $table): void {
            $table->unsignedBigInteger('max_image_bytes')->default(10485760);
            $table->unsignedBigInteger('max_video_bytes')->default(52428800);
            $table->unsignedBigInteger('max_audio_bytes')->default(20971520);
            $table->unsignedBigInteger('max_document_bytes')->default(20971520);
            $table->unsignedBigInteger('max_font_bytes')->default(5242880);
            $table->unsignedSmallInteger('min_image_ppi')->default(72);
            $table->unsignedSmallInteger('max_image_ppi')->default(150);
            $table->unsignedSmallInteger('max_gif_frames')->default(150);
            $table->boolean('use_date_path')->default(true);
        });

        Schema::create('media_upload_idempotencies', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('library', 8);
            $table->unsignedBigInteger('owner_scope')->default(0);
            $table->string('idempotency_key', 80);
            $table->char('source_checksum_sha256', 64);
            $table->unsignedBigInteger('asset_id');
            $table->timestamps();
            $table->unique(
                ['tenant_id', 'library', 'owner_scope', 'idempotency_key'],
                'media_upload_idempotency_scope_unique',
            );
            $table->index(['tenant_id', 'library', 'asset_id'], 'media_upload_idempotency_asset_idx');
        });

        foreach (DB::table('site_media_assets')->whereNotNull('upload_key')->get([
            'id', 'tenant_id', 'upload_key', 'source_checksum_sha256',
        ]) as $asset) {
            DB::table('media_upload_idempotencies')->insertOrIgnore([
                'tenant_id' => $asset->tenant_id,
                'library' => 'site',
                'owner_scope' => 0,
                'idempotency_key' => $asset->upload_key,
                'source_checksum_sha256' => $asset->source_checksum_sha256,
                'asset_id' => $asset->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (DB::table('user_media_assets')->whereNotNull('upload_key')->get([
            'id', 'tenant_id', 'owner_user_id', 'upload_key', 'source_checksum_sha256',
        ]) as $asset) {
            DB::table('media_upload_idempotencies')->insertOrIgnore([
                'tenant_id' => $asset->tenant_id,
                'library' => 'user',
                'owner_scope' => $asset->owner_user_id,
                'idempotency_key' => $asset->upload_key,
                'source_checksum_sha256' => $asset->source_checksum_sha256,
                'asset_id' => $asset->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('media_upload_idempotencies');

        Schema::table('media_library_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'max_image_bytes',
                'max_video_bytes',
                'max_audio_bytes',
                'max_document_bytes',
                'max_font_bytes',
                'min_image_ppi',
                'max_image_ppi',
                'max_gif_frames',
                'use_date_path',
            ]);
        });

        Schema::table('user_media_assets', function (Blueprint $table): void {
            $table->dropIndex('user_media_source_checksum_idx');
            $table->dropColumn(['source_checksum_sha256', 'source_byte_size']);
        });

        Schema::table('site_media_assets', function (Blueprint $table): void {
            $table->dropIndex('site_media_source_checksum_idx');
            $table->dropColumn(['source_checksum_sha256', 'source_byte_size']);
        });
    }
};
