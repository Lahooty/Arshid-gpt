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
        if (Schema::hasTable('content_pages') && Schema::hasColumn('content_pages', 'tenant_id')) {
            $duplicate = DB::table('content_pages')
                ->select('slug')
                ->groupBy('slug')
                ->havingRaw('COUNT(*) > 1')
                ->first();

            if ($duplicate !== null) {
                throw new RuntimeException(
                    'Cannot make content page slugs installation-wide: duplicate slugs exist. No rows were changed.',
                );
            }
        }

        $this->dropLegacyUnique('content_pages', 'content_pages_tenant_id_slug_unique');
        $this->convert('content_pages', [
            'content_pages_tenant_id_status_index',
            'content_pages_tenant_current_owner_idx',
        ], function (Blueprint $table): void {
            $table->unique('slug');
            $table->index('status');
            $table->index('current_owner_user_id');
        });

        $this->convert('content_page_moderation_history', [
            'content_page_moderation_history_lookup_idx',
        ], function (Blueprint $table): void {
            $table->index(['content_page_id', 'created_at']);
        });

        $this->convert('content_page_author_history', [
            'content_page_author_history_tenant_id_author_user_id_index',
            'content_page_author_history_tenant_id_content_page_id_assigned_at_index',
        ], function (Blueprint $table): void {
            $table->index(['author_user_id']);
            $table->index(['content_page_id', 'assigned_at']);
        });

        $this->convert('content_page_ownership_history', [
            'content_page_owner_history_lookup_idx',
        ], function (Blueprint $table): void {
            $table->index(['content_page_id', 'transferred_at']);
        });

        $this->convert('content_comments', [
            'content_comments_page_status_idx',
            'content_comments_author_idx',
            'content_comments_tenant_id_parent_comment_id_index',
        ], function (Blueprint $table): void {
            $table->index(['content_page_reference_id', 'status', 'created_at'], 'content_comments_page_status_idx');
            $table->index(['author_user_id', 'created_at'], 'content_comments_author_idx');
            $table->index(['parent_comment_id']);
        });

        $this->convert('content_comment_moderation_history', [
            'content_comment_history_lookup_idx',
        ], function (Blueprint $table): void {
            $table->index(['comment_reference_id', 'created_at'], 'content_comment_history_lookup_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Content tenant-scope removal is not automatically reversible. Restore from a verified backup and run a deliberate data migration.',
        );
    }

    private function dropLegacyUnique(string $table, string $constraint): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
            return;
        }

        Schema::table($table, function (Blueprint $schema) use ($constraint): void {
            $schema->dropUnique($constraint);
        });
    }

    /**
     * Drop the tenant column and its tenant-leading indexes, then add
     * installation-local indexes. Rows are never deleted or merged.
     *
     * @param list<string> $legacyIndexes
     */
    private function convert(string $table, array $legacyIndexes, Closure $addIndexes): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
            return;
        }

        Schema::table($table, function (Blueprint $schema) use ($legacyIndexes): void {
            foreach ($legacyIndexes as $index) {
                $schema->dropIndex($index);
            }
            $schema->dropColumn('tenant_id');
        });

        Schema::table($table, $addIndexes);
    }
};
