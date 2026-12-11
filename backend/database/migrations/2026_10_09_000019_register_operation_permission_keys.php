<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $keys = [
        'business.profile.view',
        'business.profile.update',
        'identity.responsibilities.view',
        'identity.responsibilities.manage',
        'identity.responsibilities.assign',
        'identity.responsibilities.approve',
    ];

    public function up(): void
    {
        Schema::create('identity_operation_permission_keys', function (Blueprint $table): void {
            $table->string('key', 201)->primary();
        });

        foreach ($this->keys as $key) {
            if (DB::table('identity_permissions')->where('key', $key)->exists()) {
                continue;
            }

            $separator = strrpos($key, '.');

            DB::table('identity_permissions')->insert([
                'key' => $key,
                'resource' => substr($key, 0, $separator),
                'action' => substr($key, $separator + 1),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('identity_operation_permission_keys')->insert(['key' => $key]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('identity_operation_permission_keys')) {
            return;
        }

        foreach (DB::table('identity_operation_permission_keys')->pluck('key') as $key) {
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

        Schema::dropIfExists('identity_operation_permission_keys');
    }
};
