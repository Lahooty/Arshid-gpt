<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    private const PERMISSION = 'identity.members.delete';

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('deleted_at')->nullable()->after('status');
            $table->foreignId('deleted_by_user_id')->nullable()->after('deleted_at')
                ->constrained('users')->nullOnDelete();
        });

        if (! DB::table('identity_permissions')->where('key', self::PERMISSION)->exists()) {
            DB::table('identity_permissions')->insert([
                'key' => self::PERMISSION,
                'resource' => 'identity.members',
                'action' => 'delete',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (Schema::hasTable('identity_operation_permission_keys')
            && ! DB::table('identity_operation_permission_keys')->where('key', self::PERMISSION)->exists()) {
            DB::table('identity_operation_permission_keys')->insert(['key' => self::PERMISSION]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('identity_permissions')->where('key', self::PERMISSION)->value('id');
        if ($permissionId !== null) {
            $referenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                || (Schema::hasTable('identity_responsibility_permissions')
                    && DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists());
            if (! $referenced) {
                if (Schema::hasTable('identity_operation_permission_keys')) {
                    DB::table('identity_operation_permission_keys')->where('key', self::PERMISSION)->delete();
                }
                DB::table('identity_permissions')->where('id', $permissionId)->delete();
            }
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('deleted_by_user_id');
            $table->dropColumn('deleted_at');
        });
    }
};
