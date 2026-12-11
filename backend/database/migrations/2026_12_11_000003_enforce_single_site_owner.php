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
        if (! Schema::hasTable('identity_site_owner')) {
            return;
        }

        if (! Schema::hasColumn('identity_site_owner', 'site_key')) {
            if (DB::table('identity_site_owner')->count() > 1) {
                throw new RuntimeException(
                    'Cannot enforce one Owner per installation: multiple Owner records exist. '
                    .'Resolve the verified Owner manually; this migration will not delete Owner records.',
                );
            }

            Schema::table('identity_site_owner', function (Blueprint $table): void {
                $table->string('site_key', 32)->default('primary')->unique();
            });
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER IF NOT EXISTS identity_site_owner_user_delete_guard
                BEFORE DELETE ON users
                FOR EACH ROW
                WHEN EXISTS (SELECT 1 FROM identity_site_owner WHERE user_id = OLD.id)
                BEGIN
                    SELECT RAISE(ABORT, 'The installation Owner cannot be deleted');
                END
                SQL);
        } elseif ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_installation_owner_delete()
                RETURNS trigger AS $$
                BEGIN
                    IF EXISTS (SELECT 1 FROM identity_site_owner WHERE user_id = OLD.id) THEN
                        RAISE EXCEPTION 'The installation Owner cannot be deleted';
                    END IF;
                    RETURN OLD;
                END;
                $$ LANGUAGE plpgsql
                SQL);
            DB::unprepared('CREATE TRIGGER identity_site_owner_user_delete_guard BEFORE DELETE ON users FOR EACH ROW EXECUTE FUNCTION prevent_installation_owner_delete()');
        } elseif ($driver === 'mysql') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER identity_site_owner_user_delete_guard
                BEFORE DELETE ON users
                FOR EACH ROW
                BEGIN
                    IF EXISTS (SELECT 1 FROM identity_site_owner WHERE user_id = OLD.id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The installation Owner cannot be deleted';
                    END IF;
                END
                SQL);
        }
    }

    public function down(): void
    {
        // Keep the singleton Owner and deletion guard invariants on rollback.
    }
};
