<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['site_media.assets.versions.delete', 'site_media.assets.versions', 'delete'],
        ['user_media.assets.versions.delete', 'user_media.assets.versions', 'delete'],
    ];

    public function up(): void
    {
        foreach (['site_media_asset_versions', 'user_media_asset_versions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->timestampTz('deleted_at')->nullable();
                $table->timestampTz('purge_after')->nullable()->index();
            });
        }

        foreach (self::PERMISSIONS as [$key, $resource, $action]) {
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                ['resource' => $resource, 'action' => $action, 'updated_at' => now(), 'created_at' => now()],
            );
            if (Schema::hasTable('identity_operation_permission_keys')) {
                DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::PERMISSIONS as [$key]) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($permissionId !== null) {
                $referenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                    || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                    || DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists();
                if (! $referenced) {
                    DB::table('identity_permissions')->where('id', $permissionId)->delete();
                }
            }
            if (Schema::hasTable('identity_operation_permission_keys')) {
                DB::table('identity_operation_permission_keys')->where('key', $key)->delete();
            }
        }

        foreach (['site_media_asset_versions', 'user_media_asset_versions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['purge_after']);
                $table->dropColumn(['deleted_at', 'purge_after']);
            });
        }
    }
};
