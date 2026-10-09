<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'sid')) {
            return;
        }

        DB::table('users')
            ->whereNotNull('sid')
            ->orderBy('id')
            ->get(['id', 'sid'])
            ->each(function (object $user): void {
                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'sid' => (string) $user->sid.strtoupper(bin2hex(random_bytes(6))),
                    ]);
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'sid')) {
            return;
        }

        DB::table('users')
            ->whereNotNull('sid')
            ->whereRaw("length(sid) >= 12")
            ->orderBy('id')
            ->get(['id', 'sid'])
            ->each(function (object $user): void {
                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'sid' => substr((string) $user->sid, 0, -12),
                    ]);
            });
    }
};
