<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SETTINGS_COLUMNS = [
        'max_file_bytes',
        'max_avatar_bytes',
        'max_image_width',
        'max_image_height',
        'webp_quality',
        'storage_quota_bytes',
        'allowed_mimes',
        'max_image_bytes',
        'max_video_bytes',
        'max_audio_bytes',
        'max_document_bytes',
        'max_font_bytes',
        'min_image_ppi',
        'max_image_ppi',
        'max_gif_frames',
        'use_date_path',
        'trash_retention_days',
    ];

    public function up(): void
    {
        $this->createSettingsTable('site_media_library_settings', false);
        $this->createSettingsTable('user_media_library_settings', true);

        $legacySettings = DB::table('media_library_settings')->get();
        foreach ($legacySettings as $legacy) {
            $values = [];
            foreach (self::SETTINGS_COLUMNS as $column) {
                if (property_exists($legacy, $column)) {
                    $values[$column] = $legacy->{$column};
                }
            }

            $timestamps = [
                'created_at' => $legacy->created_at ?? now(),
                'updated_at' => $legacy->updated_at ?? now(),
            ];

            DB::table('site_media_library_settings')->updateOrInsert(
                ['tenant_id' => $legacy->tenant_id],
                [...$values, ...$timestamps],
            );

            $ownerIds = DB::table('identity_memberships')
                ->where('tenant_id', $legacy->tenant_id)
                ->pluck('user_id')
                ->merge(DB::table('user_media_assets')
                    ->where('tenant_id', $legacy->tenant_id)
                    ->distinct()
                    ->pluck('owner_user_id'))
                ->unique()
                ->values();

            foreach ($ownerIds as $ownerId) {
                DB::table('user_media_library_settings')->updateOrInsert(
                    ['tenant_id' => $legacy->tenant_id, 'owner_user_id' => (int) $ownerId],
                    [...$values, ...$timestamps],
                );
            }
        }

        Schema::drop('media_library_settings');
    }

    public function down(): void
    {
        $this->assertRollbackIsLossless();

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
            $table->unsignedBigInteger('max_image_bytes')->default(10485760);
            $table->unsignedBigInteger('max_video_bytes')->default(52428800);
            $table->unsignedBigInteger('max_audio_bytes')->default(20971520);
            $table->unsignedBigInteger('max_document_bytes')->default(20971520);
            $table->unsignedBigInteger('max_font_bytes')->default(5242880);
            $table->unsignedSmallInteger('min_image_ppi')->default(72);
            $table->unsignedSmallInteger('max_image_ppi')->default(150);
            $table->unsignedSmallInteger('max_gif_frames')->default(150);
            $table->boolean('use_date_path')->default(true);
            $table->unsignedSmallInteger('trash_retention_days')->default(30);
            $table->timestamps();
        });

        foreach (DB::table('site_media_library_settings')->get() as $settings) {
            $values = [];
            foreach (self::SETTINGS_COLUMNS as $column) {
                $values[$column] = $settings->{$column};
            }
            DB::table('media_library_settings')->updateOrInsert(
                ['tenant_id' => $settings->tenant_id],
                [...$values, 'created_at' => $settings->created_at, 'updated_at' => $settings->updated_at],
            );
        }

        Schema::dropIfExists('user_media_library_settings');
        Schema::dropIfExists('site_media_library_settings');
    }

    private function assertRollbackIsLossless(): void
    {
        foreach (DB::table('user_media_library_settings')->get() as $userSettings) {
            $siteSettings = DB::table('site_media_library_settings')
                ->where('tenant_id', $userSettings->tenant_id)
                ->first();

            if ($siteSettings === null) {
                throw new RuntimeException(
                    'Media library settings rollback is unsafe: user settings have no matching site settings.',
                );
            }

            foreach (self::SETTINGS_COLUMNS as $column) {
                $userValue = $userSettings->{$column};
                $siteValue = $siteSettings->{$column};

                if ($column === 'allowed_mimes') {
                    $userValue = json_decode((string) $userValue, true, 512, JSON_THROW_ON_ERROR);
                    $siteValue = json_decode((string) $siteValue, true, 512, JSON_THROW_ON_ERROR);
                }

                if ($userValue != $siteValue) {
                    throw new RuntimeException(
                        'Media library settings rollback is unsafe: owner-specific settings cannot be represented by the legacy schema.',
                    );
                }
            }
        }
    }

    private function createSettingsTable(string $name, bool $ownerScoped): void
    {
        Schema::create($name, function (Blueprint $table) use ($ownerScoped): void {
            $table->id();
            $table->string('tenant_id', 100);
            if ($ownerScoped) {
                $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            }
            $table->unsignedBigInteger('max_file_bytes')->default(10485760);
            $table->unsignedBigInteger('max_avatar_bytes')->default(2097152);
            $table->unsignedInteger('max_image_width')->default(6000);
            $table->unsignedInteger('max_image_height')->default(6000);
            $table->unsignedTinyInteger('webp_quality')->default(82);
            $table->unsignedBigInteger('storage_quota_bytes')->default(1073741824);
            $table->jsonb('allowed_mimes')->default('[]');
            $table->unsignedBigInteger('max_image_bytes')->default(10485760);
            $table->unsignedBigInteger('max_video_bytes')->default(52428800);
            $table->unsignedBigInteger('max_audio_bytes')->default(20971520);
            $table->unsignedBigInteger('max_document_bytes')->default(20971520);
            $table->unsignedBigInteger('max_font_bytes')->default(5242880);
            $table->unsignedSmallInteger('min_image_ppi')->default(72);
            $table->unsignedSmallInteger('max_image_ppi')->default(150);
            $table->unsignedSmallInteger('max_gif_frames')->default(150);
            $table->boolean('use_date_path')->default(true);
            $table->unsignedSmallInteger('trash_retention_days')->default(30);
            $table->timestamps();

            if ($ownerScoped) {
                $table->unique(['tenant_id', 'owner_user_id'], 'user_media_settings_owner_unique');
            } else {
                $table->unique('tenant_id', 'site_media_settings_tenant_unique');
            }
        });
    }
};
