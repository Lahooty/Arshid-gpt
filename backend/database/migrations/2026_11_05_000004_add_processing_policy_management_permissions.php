<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'integrations.policies.view' => ['integrations.policies', 'view'],
        'integrations.policies.manage' => ['integrations.policies', 'manage'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $key => [$resource, $action]) {
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                ['resource' => $resource, 'action' => $action, 'created_at' => now(), 'updated_at' => now()],
            );

            if (Schema::hasTable('identity_operation_permission_keys')) {
                DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::PERMISSIONS) as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($permissionId === null) {
                continue;
            }

            $referenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                || (Schema::hasTable('identity_responsibility_permissions')
                    && DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists());

            if (! $referenced) {
                DB::table('identity_permissions')->where('id', $permissionId)->delete();
                if (Schema::hasTable('identity_operation_permission_keys')) {
                    DB::table('identity_operation_permission_keys')->where('key', $key)->delete();
                }
            }
        }
    }
};
