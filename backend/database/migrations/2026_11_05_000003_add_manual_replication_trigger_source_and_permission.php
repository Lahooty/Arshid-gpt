<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSION = 'integrations.replication.sync';

    public function up(): void
    {
        Schema::table('outbox_deliveries', function (Blueprint $table): void {
            $table->string('trigger_source', 20)->default('automatic')->after('status');
            $table->index(['tenant_id', 'channel', 'trigger_source', 'status']);
        });

        DB::table('identity_permissions')->updateOrInsert(
            ['key' => self::PERMISSION],
            [
                'resource' => 'integrations.replication',
                'action' => 'sync',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        if (Schema::hasTable('identity_operation_permission_keys')) {
            DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => self::PERMISSION]);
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
                DB::table('identity_permissions')->where('id', $permissionId)->delete();
                if (Schema::hasTable('identity_operation_permission_keys')) {
                    DB::table('identity_operation_permission_keys')->where('key', self::PERMISSION)->delete();
                }
            }
        }

        Schema::table('outbox_deliveries', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'channel', 'trigger_source', 'status']);
            $table->dropColumn('trigger_source');
        });
    }
};
