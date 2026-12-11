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
        if (! Schema::hasTable('identity_site_owner') || Schema::hasColumn('identity_site_owner', 'site_key')) {
            return;
        }

        $primaryOwnerId = DB::table('identity_site_owner')->min('id');
        if ($primaryOwnerId !== null) {
            DB::table('identity_site_owner')->where('id', '<>', $primaryOwnerId)->delete();
        }

        Schema::table('identity_site_owner', function (Blueprint $table): void {
            $table->string('site_key', 32)->default('primary')->unique();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('identity_site_owner') && Schema::hasColumn('identity_site_owner', 'site_key')) {
            Schema::table('identity_site_owner', function (Blueprint $table): void {
                $table->dropUnique('identity_site_owner_site_key_unique');
                $table->dropColumn('site_key');
            });
        }
    }
};
