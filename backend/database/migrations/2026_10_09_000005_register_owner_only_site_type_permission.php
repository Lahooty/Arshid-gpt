<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('identity_permissions')->updateOrInsert(
            ['key' => 'settings.site.type.change'],
            [
                'resource' => 'settings.site.type',
                'action' => 'change',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        $permissionId = DB::table('identity_permissions')
            ->where('key', 'settings.site.type.change')
            ->value('id');

        if ($permissionId !== null) {
            DB::table('identity_user_permission_overrides')
                ->where('permission_id', $permissionId)
                ->delete();
            DB::table('identity_role_permissions')
                ->where('permission_id', $permissionId)
                ->delete();
            DB::table('identity_permissions')
                ->where('id', $permissionId)
                ->delete();
        }
    }
};
