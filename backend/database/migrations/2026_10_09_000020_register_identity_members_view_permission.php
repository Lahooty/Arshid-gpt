<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const KEY = 'identity.members.view';

    public function up(): void
    {
        if (DB::table('identity_permissions')->where('key', self::KEY)->exists()) {
            return;
        }

        $separator = strrpos(self::KEY, '.');

        DB::table('identity_permissions')->insert([
            'key' => self::KEY,
            'resource' => substr(self::KEY, 0, $separator),
            'action' => substr(self::KEY, $separator + 1),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if (Schema::hasTable('identity_operation_permission_keys')) {
            DB::table('identity_operation_permission_keys')->insert(['key' => self::KEY]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('identity_permissions')
            || ! Schema::hasTable('identity_operation_permission_keys')
            || ! DB::table('identity_operation_permission_keys')->where('key', self::KEY)->exists()) {
            return;
        }

        $permissionId = DB::table('identity_permissions')->where('key', self::KEY)->value('id');

        if ($permissionId === null) {
            return;
        }

        $isReferenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
            || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
            || (Schema::hasTable('identity_responsibility_permissions')
                && DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists());

        if (! $isReferenced) {
            DB::table('identity_permissions')->where('id', $permissionId)->delete();
            DB::table('identity_operation_permission_keys')->where('key', self::KEY)->delete();
        }
    }
};
