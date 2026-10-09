<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        $duplicateUser = DB::table('identity_memberships')
            ->select('user_id')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicateUser !== null) {
            throw new RuntimeException(
                'Cannot enforce Arshida single-account identity: duplicate membership rows exist. Reconcile identity_memberships before retrying this migration.'
            );
        }

        Schema::table('identity_memberships', function (Blueprint $table): void {
            $table->unique('user_id', 'identity_memberships_user_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('identity_memberships', function (Blueprint $table): void {
            $table->dropUnique('identity_memberships_user_id_unique');
        });
    }
};
