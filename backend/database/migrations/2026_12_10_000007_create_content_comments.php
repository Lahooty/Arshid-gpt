<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = [
        'content.comments.view',
        'content.comments.create',
        'content.comments.update',
        'content.comments.review',
        'content.comments.delete',
    ];

    public function up(): void
    {
        Schema::create('content_comments', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('content_page_id')->nullable()->constrained('content_pages')->nullOnDelete();
            $table->unsignedBigInteger('content_page_reference_id')->index();
            $table->string('page_title_snapshot', 255);
            $table->string('page_slug_snapshot', 180);
            $table->foreignId('parent_comment_id')->nullable()->constrained('content_comments')->nullOnDelete();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name_snapshot', 255);
            $table->string('author_username_snapshot', 100)->nullable();
            $table->text('body');
            $table->string('status', 20)->default('waiting');
            $table->text('review_note')->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'content_page_reference_id', 'status', 'created_at'], 'content_comments_page_status_idx');
            $table->index(['tenant_id', 'author_user_id', 'created_at'], 'content_comments_author_idx');
            $table->index(['tenant_id', 'parent_comment_id']);
        });

        Schema::create('content_comment_moderation_history', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('comment_id')->nullable()->constrained('content_comments')->nullOnDelete();
            $table->unsignedBigInteger('comment_reference_id')->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name_snapshot', 255)->nullable();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->text('note')->nullable();
            $table->longText('body_snapshot')->nullable();
            $table->jsonb('attachment_asset_ids_snapshot')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'comment_reference_id', 'created_at'], 'content_comment_history_lookup_idx');
        });

        foreach (self::PERMISSIONS as $key) {
            $separator = strrpos($key, '.');
            DB::table('identity_permissions')->updateOrInsert(
                ['key' => $key],
                [
                    'resource' => substr($key, 0, $separator),
                    'action' => substr($key, $separator + 1),
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
            if (Schema::hasTable('identity_operation_permission_keys')) {
                DB::table('identity_operation_permission_keys')->insertOrIgnore(['key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('content_comment_moderation_history');
        Schema::dropIfExists('content_comments');

        foreach (self::PERMISSIONS as $key) {
            $id = DB::table('identity_permissions')->where('key', $key)->value('id');
            if ($id === null) {
                continue;
            }
            $used = DB::table('identity_role_permissions')->where('permission_id', $id)->exists()
                || DB::table('identity_user_permission_overrides')->where('permission_id', $id)->exists()
                || (Schema::hasTable('identity_responsibility_permissions')
                    && DB::table('identity_responsibility_permissions')->where('permission_id', $id)->exists());
            if (! $used) {
                DB::table('identity_permissions')->where('id', $id)->delete();
                if (Schema::hasTable('identity_operation_permission_keys')) {
                    DB::table('identity_operation_permission_keys')->where('key', $key)->delete();
                }
            }
        }
    }
};
