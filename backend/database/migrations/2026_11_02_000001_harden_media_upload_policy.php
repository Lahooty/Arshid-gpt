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

        DB::table('site_media_assets')
            ->whereExists(static fn ($query) => $query->selectRaw('1')
                ->from('site_media_derivatives')
                ->whereColumn('site_media_derivatives.asset_id', 'site_media_assets.id')
                ->where('variant', 'webp')
                ->where('status', 'ready')
                ->whereNotNull('checksum_sha256'))
            ->update([
                'checksum_sha256' => DB::raw("(SELECT checksum_sha256 FROM site_media_derivatives WHERE site_media_derivatives.asset_id = site_media_assets.id AND variant = 'webp' AND status = 'ready' AND checksum_sha256 IS NOT NULL ORDER BY created_at DESC LIMIT 1)"),
            ]);

        DB::table('user_media_assets')
            ->whereExists(static fn ($query) => $query->selectRaw('1')
                ->from('user_media_derivatives')
                ->whereColumn('user_media_derivatives.asset_id', 'user_media_assets.id')
                ->whereColumn('user_media_derivatives.owner_user_id', 'user_media_assets.owner_user_id')
                ->where('variant', 'webp')
                ->where('status', 'ready')
                ->whereNotNull('checksum_sha256'))
            ->update([
                'checksum_sha256' => DB::raw("(SELECT checksum_sha256 FROM user_media_derivatives WHERE user_media_derivatives.asset_id = user_media_assets.id AND user_media_derivatives.owner_user_id = user_media_assets.owner_user_id AND variant = 'webp' AND status = 'ready' AND checksum_sha256 IS NOT NULL ORDER BY created_at DESC LIMIT 1)"),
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
