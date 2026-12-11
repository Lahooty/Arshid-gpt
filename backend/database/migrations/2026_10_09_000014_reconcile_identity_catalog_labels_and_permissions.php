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
        DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->where('code', '1280')
            ->update([
                'label' => 'Guest Member',
                'updated_at' => now(),
            ]);

        Schema::create('identity_catalog_followup_permission_keys', function (Blueprint $table): void {
            $table->string('key', 201)->primary();
        });

        $key = 'account.profile.view';

        if (! DB::table('identity_permissions')->where('key', $key)->exists()) {
            $separator = strrpos($key, '.');

            DB::table('identity_permissions')->insert([
                'key' => $key,
                'resource' => substr($key, 0, $separator),
                'action' => substr($key, $separator + 1),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('identity_catalog_followup_permission_keys')->insert(['key' => $key]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('identity_catalog_followup_permission_keys')) {
            foreach (DB::table('identity_catalog_followup_permission_keys')->pluck('key') as $key) {
                $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');

                if ($permissionId === null) {
                    continue;
                }

                $isReferenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                    || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                    || DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists();

                if (! $isReferenced) {
                    DB::table('identity_permissions')->where('id', $permissionId)->delete();
                }
            }

            Schema::dropIfExists('identity_catalog_followup_permission_keys');
        }

        DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->where('code', '1280')
            ->update([
                'label' => 'Guest',
                'updated_at' => now(),
            ]);
    }
};
