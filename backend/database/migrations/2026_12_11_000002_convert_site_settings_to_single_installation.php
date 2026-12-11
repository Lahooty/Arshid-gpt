<?php

declare(strict_types=1);

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use Illuminate\\Support\\Str;

return new class extends Migration
{
    /** @var array<string, string> */
    private array $renames = [
        'tenant_site_profiles' => 'site_profiles',
        'tenant_site_countries' => 'site_countries',
        'tenant_settings' => 'site_settings',
        'tenant_site_identities' => 'site_identities',
        'tenant_site_domains' => 'site_domains',
        'tenant_site_seo' => 'site_seo',
        'tenant_site_sitemaps' => 'site_sitemaps',
        'tenant_business_profiles' => 'business_profiles',
        'tenant_measurement_unit_profiles' => 'site_measurement_unit_profiles',
        'tenant_url_settings' => 'url_settings',
    ];

    public function up(): void
    {
        $singletonTables = array_keys($this->renames);

        foreach ($singletonTables as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }

            // A deployment has one site. Preserve the most recently created settings
            // record as the installation-wide value; there is no tenant data to merge.
            $latestId = DB::table($tableName)->orderByDesc('id')->value('id');
            if ($latestId !== null) {
                DB::table($tableName)->where('id', '<>', $latestId)->delete();
                if ((int) $latestId !== 1) {
                    DB::table($tableName)->where('id', $latestId)->update(['id' => 1]);
                }
            }
        }

        $indexes = [
            'tenant_site_profiles' => [
                'unique' => ['tenant_site_profiles_tenant_id_unique'],
                'drop' => ['tenant_site_profiles_tenant_id_site_type_index'],
            ],
            'tenant_site_countries' => ['unique' => ['tenant_site_countries_tenant_id_unique']],
            'tenant_settings' => ['unique' => ['tenant_settings_tenant_id_unique']],
            'tenant_site_identities' => ['unique' => ['tenant_site_identities_tenant_id_unique']],
            'tenant_site_domains' => ['unique' => ['tenant_site_domains_tenant_id_unique']],
            'tenant_site_seo' => ['unique' => ['tenant_site_seo_tenant_id_unique']],
            'tenant_site_sitemaps' => ['unique' => ['tenant_site_sitemaps_tenant_id_unique']],
            'tenant_business_profiles' => [
                'unique' => ['tenant_business_profiles_tenant_id_unique'],
                'drop' => ['tenant_business_profiles_tenant_id_entity_type_index'],
            ],
            'tenant_measurement_unit_profiles' => [
                'unique' => ['tenant_measurement_unit_profiles_tenant_id_unique'],
                'drop' => ['tenant_measurement_unit_profiles_tenant_id_country_code_index'],
            ],
            'tenant_url_settings' => ['unique' => ['tenant_url_settings_tenant_id_unique']],
        ];

        foreach ($indexes as $tableName => $definitions) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($definitions): void {
                foreach ($definitions['drop'] ?? [] as $index) {
                    $table->dropIndex($index);
                }
                foreach ($definitions['unique'] ?? [] as $index) {
                    $table->dropUnique($index);
                }
                $table->dropColumn('tenant_id');
            });
        }

        foreach ($this->renames as $from => $to) {
            if (Schema::hasTable($from) && ! Schema::hasTable($to)) {
                Schema::rename($from, $to);
            }
        }

        if (Schema::hasTable('identity_site_type_migrations') && Schema::hasColumn('identity_site_type_migrations', 'tenant_id')) {
            Schema::table('identity_site_type_migrations', function (Blueprint $table): void {
                $table->dropIndex('identity_site_type_migrations_tenant_id_index');
                $table->dropColumn('tenant_id');
            });
        }
    }

    public function down(): void
    {
        $reverse = array_flip($this->renames);
        foreach ($reverse as $from => $to) {
            if (Schema::hasTable($from) && ! Schema::hasTable($to)) {
                Schema::rename($from, $to);
            }
        }

        $columns = [
            'tenant_site_profiles' => ['type' => 'string', 'length' => 100, 'unique' => true, 'index' => true],
            'tenant_site_countries' => ['type' => 'string', 'length' => 100, 'unique' => true],
            'tenant_settings' => ['type' => 'string', 'length' => 100, 'unique' => true],
            'tenant_site_identities' => ['type' => 'uuid', 'unique' => true],
            'tenant_site_domains' => ['type' => 'uuid', 'unique' => true],
            'tenant_site_seo' => ['type' => 'uuid', 'unique' => true],
            'tenant_site_sitemaps' => ['type' => 'uuid', 'unique' => true],
            'tenant_business_profiles' => ['type' => 'uuid', 'unique' => true, 'index' => true],
            'tenant_measurement_unit_profiles' => ['type' => 'string', 'length' => 100, 'unique' => true, 'index' => true],
            'tenant_url_settings' => ['type' => 'string', 'length' => 100, 'unique' => true],
        ];

        foreach ($columns as $tableName => $definition) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'tenant_id')) {
                continue;
            }

            $legacyTenantId = $definition['type'] === 'uuid' ? (string) Str::uuid() : 'legacy-site';
            Schema::table($tableName, function (Blueprint $table) use ($definition, $tableName): void {
                if ($definition['type'] === 'uuid') {
                    $table->uuid('tenant_id')->nullable()->unique();
                } else {
                    $table->string('tenant_id', $definition['length'])->nullable()->unique();
                }
                if ($definition['index'] ?? false) {
                    if ($tableName === 'tenant_site_profiles') {
                        $table->index(['tenant_id', 'site_type']);
                    } elseif ($tableName === 'tenant_business_profiles') {
                        $table->index(['tenant_id', 'entity_type']);
                    } elseif ($tableName === 'tenant_measurement_unit_profiles') {
                        $table->index(['tenant_id', 'country_code']);
                    }
                }
            });
            DB::table($tableName)->whereNull('tenant_id')->update(['tenant_id' => $legacyTenantId]);
            Schema::table($tableName, function (Blueprint $table) use ($definition): void {
                if ($definition['type'] === 'uuid') {
                    $table->uuid('tenant_id')->nullable(false)->change();
                } else {
                    $table->string('tenant_id', $definition['length'])->nullable(false)->change();
                }
            });
        }

        if (Schema::hasTable('identity_site_type_migrations') && ! Schema::hasColumn('identity_site_type_migrations', 'tenant_id')) {
            Schema::table('identity_site_type_migrations', function (Blueprint $table): void {
                $table->string('tenant_id', 100)->default('legacy-site')->index();
            });
        }
    }
};
