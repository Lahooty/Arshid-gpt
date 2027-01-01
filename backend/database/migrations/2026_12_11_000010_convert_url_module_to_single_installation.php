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
        $this->assertUnique('url_identities', ['content_type', 'content_id']);
        $this->assertUnique('url_identities', ['canonical_path']);
        $this->assertUnique('url_redirects', ['source_path']);
        $this->assertUnique('short_links', ['code']);
        $this->assertUnique('url_content_tombstones', ['content_type', 'content_id']);

        $this->dropTenantPartition('url_identities', [
            'unique' => ['url_identities_tenant_id_content_type_content_id_unique', 'url_identities_tenant_id_canonical_path_unique'],
            'indexes' => ['url_identities_tenant_id_content_type_public_id_index', 'url_identities_tenant_id_is_indexable_content_type_index'],
        ], function (Blueprint $table): void {
            $table->unique(['content_type', 'content_id'], 'url_identities_content_identity_unique');
            $table->unique('canonical_path', 'url_identities_canonical_path_unique');
            $table->index(['content_type', 'public_id'], 'url_identities_content_public_id_index');
            $table->index(['is_indexable', 'content_type'], 'url_identities_indexable_content_type_index');
        });

        $this->dropTenantPartition('url_redirects', [
            'unique' => ['url_redirects_tenant_id_source_path_unique'],
            'indexes' => ['url_redirects_tenant_id_url_identity_id_index'],
        ], function (Blueprint $table): void {
            $table->unique('source_path', 'url_redirects_source_path_unique');
            $table->index('url_identity_id', 'url_redirects_identity_index');
        });

        $this->dropTenantPartition('short_links', [
            'unique' => ['short_links_tenant_id_code_unique'],
            'indexes' => ['short_links_tenant_id_url_identity_id_index'],
        ], function (Blueprint $table): void {
            $table->unique('code', 'short_links_code_unique');
            $table->index('url_identity_id', 'short_links_identity_index');
        });

        $this->dropTenantPartition('url_content_tombstones', [
            'unique' => ['url_content_tombstones_identity_unique'],
            'indexes' => [],
        ], function (Blueprint $table): void {
            $table->unique(['content_type', 'content_id'], 'url_content_tombstones_identity_unique');
        });
    }

    private function assertUnique(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        $duplicate = DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1')->first();
        if ($duplicate !== null) {
            throw new RuntimeException('Cannot convert '.$table.' to single-installation URL storage: duplicate global key on ['.implode(', ', $columns).']. No rows were changed or deleted.');
        }
    }

    private function dropTenantPartition(string $tableName, array $indexes, Closure $addGlobalIndexes): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
            return;
        }
        Schema::table($tableName, function (Blueprint $table) use ($indexes): void {
            foreach ($indexes['indexes'] as $index) {
                $table->dropIndex($index);
            }
            foreach ($indexes['unique'] as $index) {
                $table->dropUnique($index);
            }
            $table->dropColumn('tenant_id');
        });
        Schema::table($tableName, $addGlobalIndexes);
    }

    public function down(): void
    {
        $definitions = [
            'url_identities' => ['unique' => [['tenant_id', 'content_type', 'content_id'], ['tenant_id', 'canonical_path']], 'indexes' => [['tenant_id', 'content_type', 'public_id'], ['tenant_id', 'is_indexable', 'content_type']]],
            'url_redirects' => ['unique' => [['tenant_id', 'source_path']], 'indexes' => [['tenant_id', 'url_identity_id']]],
            'short_links' => ['unique' => [['tenant_id', 'code']], 'indexes' => [['tenant_id', 'url_identity_id']]],
            'url_content_tombstones' => ['unique' => [['tenant_id', 'content_type', 'content_id']], 'indexes' => []],
        ];
        foreach ($definitions as $tableName => $definition) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }
            // Tombstones reuse the historical index name, so drop the global
            // unique key before restoring the legacy partitioned constraint.
            if ($tableName === 'url_content_tombstones') {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropUnique('url_content_tombstones_identity_unique');
                });
            }
            Schema::table($tableName, function (Blueprint $table) use ($definition): void {
                $table->string('tenant_id', 64)->default('legacy-site');
                foreach ($definition['unique'] as $columns) {
                    $table->unique($columns);
                }
                foreach ($definition['indexes'] as $columns) {
                    $table->index($columns);
                }
            });
        }
        foreach ([
            'url_identities' => ['unique' => ['url_identities_content_identity_unique', 'url_identities_canonical_path_unique'], 'indexes' => ['url_identities_content_public_id_index', 'url_identities_indexable_content_type_index']],
            'url_redirects' => ['unique' => ['url_redirects_source_path_unique'], 'indexes' => ['url_redirects_identity_index']],
            'short_links' => ['unique' => ['short_links_code_unique'], 'indexes' => ['short_links_identity_index']],
        ] as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($indexes): void {
                foreach ($indexes['unique'] as $index) {
                    $table->dropUnique($index);
                }
                foreach ($indexes['indexes'] as $index) {
                    $table->dropIndex($index);
                }
            });
        }
    }
};
