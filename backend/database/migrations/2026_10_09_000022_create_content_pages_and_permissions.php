<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $keys = ['content.pages.view', 'content.pages.create', 'content.pages.update', 'content.pages.delete'];

    public function up(): void
    {
        Schema::create('content_pages', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->string('title', 255);
            $table->string('slug', 180);
            $table->json('blocks');
            $table->string('status', 20)->default('draft');
            $table->timestamps();
            $table->unique(['tenant_id', 'slug']);
            $table->index(['tenant_id', 'status']);
        });
        foreach ($this->keys as $key) {
            if (! DB::table('identity_permissions')->where('key', $key)->exists()) {
                $separator = strrpos($key, '.');
                DB::table('identity_permissions')->insert([
                    'key' => $key, 'resource' => substr($key, 0, $separator), 'action' => substr($key, $separator + 1),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (Schema::hasTable('identity_operation_permission_keys')
                && ! DB::table('identity_operation_permission_keys')->where('key', $key)->exists()) {
                DB::table('identity_operation_permission_keys')->insert(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        foreach ($this->keys as $key) {
            $permissionId = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($permissionId === null) {
                continue;
            }
            $referenced = DB::table('identity_role_permissions')->where('permission_id', $permissionId)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $permissionId)->exists()
                || DB::table('identity_responsibility_permissions')->where('permission_id', $permissionId)->exists();
            if (! $referenced) {
                DB::table('identity_operation_permission_keys')->where('key', $key)->delete();
                DB::table('identity_permissions')->where('id', $permissionId)->delete();
            }
        }
        Schema::dropIfExists('content_pages');
    }
};
