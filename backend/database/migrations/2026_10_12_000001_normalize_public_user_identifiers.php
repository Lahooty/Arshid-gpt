<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'username')) {
            return;
        }

        foreach (DB::table('users')->orderBy('id')->get(['id', 'username']) as $user) {
            $current = (string) ($user->username ?? '');
            if (preg_match('/^[A-Za-z0-9]{1,64}$/', $current) === 1) {
                continue;
            }

            $base = Str::lower(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($current)) ?? '');
            if ($base === '') {
                $base = 'user'.(string) $user->id;
            }

            $username = substr($base, 0, 64);
            while (DB::table('users')->where('username', $username)->where('id', '<>', $user->id)->exists()) {
                $username = substr($base, 0, 58).Str::lower(Str::random(6));
            }

            DB::table('users')->where('id', $user->id)->update(['username' => $username]);
        }
    }

    public function down(): void
    {
        // Public identifiers are intentionally normalized; the previous value is not recoverable.
    }
};
