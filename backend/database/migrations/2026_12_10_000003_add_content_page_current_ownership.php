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
        Schema::table('content_pages', function (Blueprint $table): void {
            $table->foreignId('current_owner_user_id')->nullable()->after('author_user_id')
                ->constrained('users')->restrictOnDelete();
            $table->index(['tenant_id', 'current_owner_user_id'], 'content_pages_tenant_current_owner_idx');
        });

        DB::table('content_pages')
            ->whereNotNull('author_user_id')
            ->update(['current_owner_user_id' => DB::raw('author_user_id')]);

        Schema::create('content_page_ownership_history', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('content_page_id')->constrained('content_pages')->cascadeOnDelete();
            $table->foreignId('previous_owner_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('new_owner_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('transferred_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 60);
            $table->timestamp('transferred_at')->useCurrent();
            $table->index(['tenant_id', 'content_page_id', 'transferred_at'], 'content_page_owner_history_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_page_ownership_history');
        Schema::table('content_pages', function (Blueprint $table): void {
            $table->dropIndex('content_pages_tenant_current_owner_idx');
            $table->dropConstrainedForeignId('current_owner_user_id');
        });
    }
};
