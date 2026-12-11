<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('identity_membership_responsibilities', function (Blueprint $table): void {
            $table->foreignId('rejected_by_user_id')->nullable()->after('approved_by_user_id')->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('approved_at');
        });
    }

    public function down(): void
    {
        Schema::table('identity_membership_responsibilities', function (Blueprint $table): void {
            $table->dropForeign(['rejected_by_user_id']);
            $table->dropColumn(['rejected_by_user_id', 'rejected_at']);
        });
    }
};
