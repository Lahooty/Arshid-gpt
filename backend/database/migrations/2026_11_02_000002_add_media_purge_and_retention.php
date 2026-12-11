<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['site_media.assets', 'purge', 'site_media.assets.purge'],
        ['user_media.assets', 'purge', 'user_media.assets.purge'],
    ];

    public function up(): void
    {
        Schema::table('media_library_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('trash_retention_days')->default(30);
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

        Schema::table('media_library_settings', function (Blueprint $table): void {
            $table->dropColumn('trash_retention_days');
        });
    }
};
