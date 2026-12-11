<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('identity_groups')) {
            return;
        }

        // Merge same-named groups left behind by the former per-account model.
        $duplicates = DB::table('identity_groups')
            ->select('name')
            ->groupBy('name')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('name');

        foreach ($duplicates as $name) {
            $ids = DB::table('identity_groups')->where('name', $name)->orderBy('id')->pluck('id');
            $keepId = (int) $ids->first();

            foreach ($ids->skip(1) as $duplicateId) {
                $duplicateId = (int) $duplicateId;

                $roleRows = DB::table('identity_group_roles')->where('group_id', $duplicateId)->get();
                foreach ($roleRows as $row) {
                    DB::table('identity_group_roles')->insertOrIgnore([
                        'group_id' => $keepId, 'role_id' => $row->role_id,
                        'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                    ]);
                }

                $userRows = DB::table('identity_user_groups')->where('group_id', $duplicateId)->whereNotNull('user_id')->get();
                foreach ($userRows as $row) {
                    DB::table('identity_user_groups')->insertOrIgnore([
                        'user_id' => $row->user_id, 'group_id' => $keepId,
                        'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                    ]);
                }

                DB::table('identity_groups')->where('id', $duplicateId)->delete();
            }
        }

        if (Schema::hasIndex('identity_groups', 'identity_groups_name_index')) {
            Schema::table('identity_groups', function (Blueprint $table): void {
                $table->dropIndex('identity_groups_name_index');
            });
        }
        Schema::table('identity_groups', function (Blueprint $table): void {
            $table->unique('name', 'identity_groups_name_unique');
        });

        if (Schema::hasTable('identity_user_groups') && Schema::hasColumn('identity_user_groups', 'membership_id')) {
            Schema::table('identity_user_groups', function (Blueprint $table): void {
                $table->dropUnique('identity_user_groups_membership_id_group_id_unique');
                $table->dropForeign('identity_user_groups_membership_id_foreign');
                $table->dropColumn('membership_id');
            });
        }

        if (Schema::hasTable('identity_user_groups') && ! Schema::hasIndex('identity_user_groups', 'identity_user_groups_user_id_group_id_unique')) {
            Schema::table('identity_user_groups', function (Blueprint $table): void {
                $table->unique(['user_id', 'group_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('identity_user_groups') && ! Schema::hasColumn('identity_user_groups', 'membership_id')) {
            Schema::table('identity_user_groups', function (Blueprint $table): void {
                $table->foreignId('membership_id')->nullable()->constrained('identity_memberships')->cascadeOnDelete();
            });
        }
        if (Schema::hasTable('identity_groups') && Schema::hasIndex('identity_groups', 'identity_groups_name_unique')) {
            Schema::table('identity_groups', function (Blueprint $table): void {
                $table->dropUnique('identity_groups_name_unique');
                $table->index('name', 'identity_groups_name_index');
            });
        }
    }
};
