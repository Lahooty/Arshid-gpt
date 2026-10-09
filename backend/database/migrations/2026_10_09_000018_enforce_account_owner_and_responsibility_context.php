<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('accounts')->whereNull('owner_user_id')->exists()) {
            throw new RuntimeException(
                'Cannot enforce account ownership: accounts.owner_user_id contains NULL. '
                .'Reconcile each account with its verified owner before retrying this migration.',
            );
        }

        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropForeign(['owner_user_id']);
            $table->foreignId('owner_user_id')->nullable(false)->change();
            $table->foreign('owner_user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Deliberately keep the ownership invariant in place when rolling back
        // application code; weakening account ownership would be unsafe.
    }
};
