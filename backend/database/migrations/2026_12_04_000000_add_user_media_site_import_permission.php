<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    private const PERMISSION = 'user_media.assets.import_site_asset';

    public function up(): void
    {
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => self::PERMISSION],
            [
                'resource' => 'user_media.assets',
                'action' => 'import_site_asset',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        if (Schema::hasTable('identity_operation_permission_keys')) {
            DB::table('identity_operation_permission_keys')->insertOrIgnore([
                'key' => self::PERMISSION,
            ]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('identity_permissions')
            ->where('key', self::PERMISSION)
            ->value('id');

        $isAssigned = $permissionId !== null && (
            DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
            || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
            || (Schema::hasTable('identity_responsibility_permissions')
                && DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists())
        );

        if (! $isAssigned && $permissionId !== null) {
            DB::table('identity_permissions')->where('id', $permissionId)->delete();
        }

        if (! $isAssigned && Schema::hasTable('identity_operation_permission_keys')) {
            DB::table('identity_operation_permission_keys')
                ->where('key', self::PERMISSION)
                ->delete();
        }
    }
};
