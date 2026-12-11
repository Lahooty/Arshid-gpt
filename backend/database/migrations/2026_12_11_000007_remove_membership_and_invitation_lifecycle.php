<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('identity_membership_responsibilities');
        Schema::dropIfExists('identity_memberships');
        Schema::dropIfExists('identity_invitations');

        if (Schema::hasTable('identity_settings')) {
            DB::table('identity_settings')->where('key', 'invitation_expiry_days')->delete();
        }

        foreach (['identity.invitations.view', 'identity.invitations.manage'] as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($permissionId === null) {
                continue;
            }
            DB::table('identity_role_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->delete();
            if (Schema::hasTable('identity_responsibility_permissions')) {
                DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->delete();
            }
            DB::table('identity_permissions')->where('id', $permissionId)->delete();
        }

        foreach (['identity_operation_permission_keys', 'identity_catalog_followup_permission_keys', 'identity_builtin_template_permission_keys'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->whereIn('key', ['identity.invitations.view', 'identity.invitations.manage'])->delete();
            }
        }
    }

    public function down(): void
    {
        // Membership and invitation records are intentionally not recreated.
    }
};
