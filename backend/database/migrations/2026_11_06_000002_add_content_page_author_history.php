<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_pages', function (Blueprint $table): void {
            $table->foreignId('author_user_id')->nullable()->after('tenant_id')
                ->constrained('users')->nullOnDelete();
            $table->index(['tenant_id', 'author_user_id']);
        });

        Schema::create('content_page_author_history', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id', 100);
            $table->foreignId('content_page_id')->constrained('content_pages')->cascadeOnDelete();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->useCurrent();
            $table->index(['tenant_id', 'content_page_id', 'assigned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_page_author_history');
        Schema::table('content_pages', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'author_user_id']);
            $table->dropConstrainedForeignId('author_user_id');
        });
    }
};
