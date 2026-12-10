<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    /**
     * This installation belongs to one website and one database. Tenant and
     * membership boundaries have no meaning in this schema.
     *
     * The migration is intentionally destructive: the project has no
     * operational data that needs to be preserved during this reset.
     */
    public function up(): void
    {
        $tables = collect(Schema::getTables())
            ->map(static fn (array $table): string => (string) ($table['name'] ?? ''))
            ->filter(static fn (string $table): bool => $table !== '')
            ->values();

        $obsoleteTables = $tables->filter(static fn (string $table): bool =>
            str_contains($table, 'membership')
            || in_array($table, ['accounts', 'identity_user_groups'], true)
        )->all();

        // Remove foreign keys pointing at obsolete membership/account tables
        // before dropping them, including constraints declared by other modules.
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $foreignKeys = Schema::getForeignKeys($table);
            foreach ($foreignKeys as $foreignKey) {
                if (in_array($foreignKey['foreign_table'] ?? null, $obsoleteTables, true)) {
                    Schema::table($table, static function (Blueprint $blueprint) use ($foreignKey): void {
                        $blueprint->dropForeign($foreignKey['name']);
                    });
                }
            }
        }

        foreach ($obsoleteTables as $table) {
            Schema::dropIfExists($table);
        }

        // A direct user-to-role/group/responsibility model replaces membership
        // records. Remove any remaining membership_id references rather than
        // retaining a hidden dependency in an unrelated table.
        foreach (collect(Schema::getTables())->pluck('name')->filter()->values() as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $columns = collect(Schema::getColumns($table))->pluck('name');
            if (! $columns->contains('membership_id')) {
                continue;
            }

            $foreignKeys = Schema::getForeignKeys($table);
            foreach ($foreignKeys as $foreignKey) {
                if (in_array('membership_id', $foreignKey['columns'] ?? [], true)) {
                    Schema::table($table, static function (Blueprint $blueprint) use ($foreignKey): void {
                        $blueprint->dropForeign($foreignKey['name']);
                    });
                }
            }

            foreach (Schema::getIndexes($table) as $index) {
                if (in_array('membership_id', $index['columns'] ?? [], true) && ! ($index['primary'] ?? false)) {
                    Schema::table($table, static function (Blueprint $blueprint) use ($index): void {
                        $blueprint->dropIndex($index['name']);
                    });
                }
            }

            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('membership_id');
            });
        }

        // Remove every tenant_id column, its foreign keys, and indexes from
        // every remaining table. This is schema-wide, not a hand-picked list.
        foreach (collect(Schema::getTables())->pluck('name')->filter()->values() as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $columns = collect(Schema::getColumns($table))->pluck('name');
            if (! $columns->contains('tenant_id')) {
                continue;
            }

            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if (in_array('tenant_id', $foreignKey['columns'] ?? [], true)) {
                    Schema::table($table, static function (Blueprint $blueprint) use ($foreignKey): void {
                        $blueprint->dropForeign($foreignKey['name']);
                    });
                }
            }

            foreach (Schema::getIndexes($table) as $index) {
                if (in_array('tenant_id', $index['columns'] ?? [], true) && ! ($index['primary'] ?? false)) {
                    Schema::table($table, static function (Blueprint $blueprint) use ($index): void {
                        $blueprint->dropIndex($index['name']);
                    });
                }
            }

            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('tenant_id');
            });
        }
    }

    public function down(): void
    {
        // Intentionally irreversible: restoring multi-tenancy would recreate
        // the architecture this single-site installation explicitly removed.
    }
};
