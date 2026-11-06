<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automation_campaign_runs', function (Blueprint $table): void {
            $table->timestamp('queued_at')->nullable()->after('scheduled_for');
            $table->timestamp('prepared_at')->nullable()->after('queued_at');
            $table->index(['status', 'scheduled_for', 'queued_at'], 'automation_run_dispatch_idx');
        });
    }

    public function down(): void
    {
        Schema::table('automation_campaign_runs', function (Blueprint $table): void {
            $table->dropIndex('automation_run_dispatch_idx');
            $table->dropColumn(['queued_at', 'prepared_at']);
        });
    }
};
