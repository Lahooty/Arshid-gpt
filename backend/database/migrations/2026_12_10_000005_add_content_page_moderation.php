<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['content.pages.submit', 'content.pages.review'];

    public function up(): void
    {
        Schema::table('content_pages', function (Blueprint $table): void {
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });

        Schema::create('content_page_moderation_history', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('content_page_id')->constrained('content_pages')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'content_page_id', 'created_at'], 'content_page_moderation_history_lookup_idx');
        });

        foreach (self::PERMISSIONS as $key) {
            if (! DB::table('identity_permissions')->where('key', $key)->exists()) {
                $separator = strrpos($key, '.');
                DB::table('identity_permissions')->insert([
                    'key' => $key,
                    'resource' => substr($key, 0, $separator),
                    'action' => substr($key, $separator + 1),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            if (Schema::hasTable('identity_operation_permission_keys')) {
                DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('content_page_moderation_history');
        Schema::table('content_pages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reviewed_by_user_id');
            $table->dropColumn(['review_note', 'reviewed_at', 'submitted_at']);
        });
        foreach (self::PERMISSIONS as $key) {
            $id = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($id === null) {
                continue;
            }
            $used = DB::table('identity_role_permissions')->where('permission_id', $id)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $id)->exists()
                || (Schema::hasTable('identity_responsibility_permissions') && DB::table('identity_responsibility_permissions')->where('permission_id', $id)->exists());
            if (! $used) {
                DB::table('identity_permissions')->where('id', $id)->delete();
                if (Schema::hasTable('identity_operation_permission_keys')) {
                    DB::table('identity_operation_permission_keys')->where('key', $key)->delete();
                }
            }
        }
    }
};
