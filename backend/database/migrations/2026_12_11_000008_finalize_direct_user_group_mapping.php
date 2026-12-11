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
        if (! Schema::hasTable('identity_groups')) {
            return;
        }

        if (Schema::hasTable('identity_user_groups')) {
            if (! Schema::hasColumn('identity_user_groups', 'user_id')) {
                Schema::table('identity_user_groups', function (Blueprint $table): void {
                    $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->cascadeOnDelete();
                });
            }

            if (Schema::hasColumn('identity_user_groups', 'membership_id')
                && Schema::hasTable('identity_memberships')) {
                DB::table('identity_user_groups as ug')
                    ->join('identity_memberships as m', 'm.id', '=', 'ug.membership_id')
                    ->whereNull('ug.user_id')
                    ->update(['ug.user_id' => DB::raw('m.user_id')]);
            }
        }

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

                if (Schema::hasTable('identity_group_roles')) {
                    foreach (DB::table('identity_group_roles')->where('group_id', $duplicateId)->get() as $row) {
                        DB::table('identity_group_roles')->insertOrIgnore([
                            'group_id' => $keepId, 'role_id' => $row->role_id,
                            'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                        ]);
                    }
                }

                if (Schema::hasTable('identity_user_groups')) {
                    foreach (DB::table('identity_user_groups')->where('group_id', $duplicateId)->whereNotNull('user_id')->get() as $row) {
                        DB::table('identity_user_groups')->insertOrIgnore([
                            'user_id' => $row->user_id, 'group_id' => $keepId,
                            'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                        ]);
                    }
                }

                DB::table('identity_groups')->where('id', $duplicateId)->delete();
            }
        }

        if (Schema::hasColumn('identity_groups', 'tenant_id')) {
            foreach (Schema::getIndexes('identity_groups') as $index) {
                if (in_array('tenant_id', $index['columns'] ?? [], true)) {
                    Schema::table('identity_groups', function (Blueprint $table) use ($index): void {
                        if (($index['unique'] ?? false) === true) {
                            $table->dropUnique($index['name']);
                        } else {
                            $table->dropIndex($index['name']);
                        }
                    });
                }
            }

            Schema::table('identity_groups', function (Blueprint $table): void {
                $table->dropColumn('tenant_id');
            });
        }

        if (Schema::hasTable('identity_user_groups') && Schema::hasColumn('identity_user_groups', 'membership_id')) {
            foreach (Schema::getIndexes('identity_user_groups') as $index) {
                if (in_array('membership_id', $index['columns'] ?? [], true)) {
                    Schema::table('identity_user_groups', function (Blueprint $table) use ($index): void {
                        if (($index['unique'] ?? false) === true) {
                            $table->dropUnique($index['name']);
                        } else {
                            $table->dropIndex($index['name']);
                        }
                    });
                }
            }

            foreach (Schema::getForeignKeys('identity_user_groups') as $foreign) {
                if (in_array('membership_id', $foreign['columns'] ?? [], true)) {
                    Schema::table('identity_user_groups', function (Blueprint $table) use ($foreign): void {
                        $table->dropForeign($foreign['name']);
                    });
                }
            }

            Schema::table('identity_user_groups', function (Blueprint $table): void {
                $table->dropColumn('membership_id');
            });
        }

        if (Schema::hasTable('identity_user_groups')) {
            DB::table('identity_user_groups')->whereNull('user_id')->delete();
            Schema::table('identity_user_groups', function (Blueprint $table): void {
                $table->foreignId('user_id')->nullable(false)->change();
            });
            $hasUserGroupUnique = false;
            foreach (Schema::getIndexes('identity_user_groups') as $index) {
                if (($index['unique'] ?? false) === true && ($index['columns'] ?? []) === ['user_id', 'group_id']) {
                    $hasUserGroupUnique = true;
                    break;
                }
            }
            if (! $hasUserGroupUnique) {
                Schema::table('identity_user_groups', function (Blueprint $table): void {
                    $table->unique(['user_id', 'group_id'], 'identity_user_groups_user_id_group_id_unique');
                });
            }
        }

        $hasNameUnique = false;
        foreach (Schema::getIndexes('identity_groups') as $index) {
            if (($index['unique'] ?? false) === true && ($index['columns'] ?? []) === ['name']) {
                $hasNameUnique = true;
                break;
            }
        }
        if (! $hasNameUnique) {
            Schema::table('identity_groups', function (Blueprint $table): void {
                $table->unique('name', 'identity_groups_name_unique');
            });
        }
    }

    public function down(): void
    {
        // Restoring tenant and membership ownership would reintroduce the removed model.
    }
};
