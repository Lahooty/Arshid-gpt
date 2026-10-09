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

        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_account_owner_change()
                RETURNS trigger AS $$
                BEGIN
                    IF NEW.owner_user_id IS DISTINCT FROM OLD.owner_user_id THEN
                        RAISE EXCEPTION 'Account ownership is immutable';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::unprepared(
                'CREATE TRIGGER accounts_owner_immutable BEFORE UPDATE OF owner_user_id ON accounts '
                .'FOR EACH ROW EXECUTE FUNCTION prevent_account_owner_change()',
            );
        } elseif ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER IF NOT EXISTS accounts_owner_immutable
                BEFORE UPDATE OF owner_user_id ON accounts
                FOR EACH ROW
                WHEN NEW.owner_user_id IS NOT OLD.owner_user_id
                BEGIN
                    SELECT RAISE(ABORT, 'Account ownership is immutable');
                END
                SQL);
        } elseif ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER accounts_owner_immutable
                BEFORE UPDATE ON accounts
                FOR EACH ROW
                BEGIN
                    IF NOT (OLD.owner_user_id <=> NEW.owner_user_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Account ownership is immutable';
                    END IF;
                END
                SQL);
        }
    }

    public function down(): void
    {
        // Deliberately keep the ownership invariant in place when rolling back
        // application code; weakening account ownership would be unsafe.
    }
};
