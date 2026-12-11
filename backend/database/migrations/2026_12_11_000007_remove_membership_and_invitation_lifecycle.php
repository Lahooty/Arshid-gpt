<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Check archive names before touching data. Legacy records are retained
        // as history; only their runtime tenant discriminator is removed.
        foreach ([
            'identity_membership_history' => 'identity_memberships',
            'identity_responsibility_assignment_history' => 'identity_membership_responsibilities',
            'identity_invitation_history' => 'identity_invitations',
        ] as $archive => $source) {
            if (Schema::hasTable($archive) && Schema::hasTable($source)) {
                throw new RuntimeException(
                    "Both {$source} and {$archive} exist. Resolve the archive collision before migrating; no records were changed.",
                );
            }
        }

        if (Schema::hasTable('identity_memberships')) {
            $duplicate = DB::table('identity_memberships')
                ->select('user_id')->groupBy('user_id')->havingRaw('COUNT(*) > 1')->first();
            if ($duplicate !== null) {
                throw new RuntimeException(
                    "User {$duplicate->user_id} has multiple legacy membership records. "
                    .'Resolve the records before removing tenant scope; no membership history was deleted.',
                );
            }

            // A revoked/inactive membership must not become an active direct
            // user merely because the membership join is removed.
            DB::table('users')
                ->whereIn('id', DB::table('identity_memberships')->where('status', '<>', 'active')->select('user_id'))
                ->where('status', 'active')
                ->update(['status' => 'suspended', 'updated_at' => now()]);
        }

        if (Schema::hasTable('identity_membership_responsibilities')
            && ! Schema::hasTable('identity_responsibility_assignment_history')) {
            Schema::rename('identity_membership_responsibilities', 'identity_responsibility_assignment_history');
        }

        if (Schema::hasTable('identity_memberships')
            && ! Schema::hasTable('identity_membership_history')) {
            if (Schema::hasColumn('identity_memberships', 'tenant_id')) {
                Schema::table('identity_memberships', function (Blueprint $table): void {
                    $table->dropUnique('identity_memberships_tenant_id_user_id_unique');
                    $table->dropColumn('tenant_id');
                    $table->unique('user_id', 'identity_membership_history_user_unique');
                });
            }
            Schema::rename('identity_memberships', 'identity_membership_history');
        }

        if (Schema::hasTable('identity_invitations')
            && ! Schema::hasTable('identity_invitation_history')) {
            if (Schema::hasColumn('identity_invitations', 'tenant_id')) {
                Schema::table('identity_invitations', function (Blueprint $table): void {
                    $table->dropIndex('identity_invitations_tenant_id_status_created_at_index');
                    $table->dropIndex('identity_invitations_tenant_id_email_index');
                    $table->dropColumn('tenant_id');
                    $table->index(['status', 'created_at'], 'identity_invitation_history_status_created_idx');
                    $table->index('email', 'identity_invitation_history_email_idx');
                });
            }
            Schema::rename('identity_invitations', 'identity_invitation_history');
        }

        // Keep legacy invitation settings and permission catalog entries as
        // historical configuration. Removing the feature does not require
        // erasing its audit/configuration records.
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Archived membership and invitation history cannot be restored to tenant-scoped runtime tables automatically.',
        );
    }
};
