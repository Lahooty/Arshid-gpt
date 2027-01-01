<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Executable architecture boundary checks (ADR 0001, rules 2-5).
 *
 * These checks inspect the actual module source files so PHPUnit records real
 * assertions instead of treating PHPat rule-builder return values as risky.
 * The boundaries must never be weakened to make CI pass (rule 18).
 */
final class ModuleBoundariesTest extends TestCase
{
    #[Test]
    public function domain_layer_does_not_depend_on_eloquent(): void
    {
        $domainFiles = array_values(array_filter(
            $this->modulePhpFiles(),
            static fn (string $path): bool => str_contains($path, DIRECTORY_SEPARATOR.'Domain'.DIRECTORY_SEPARATOR),
        ));

        self::assertNotEmpty($domainFiles, 'Expected module domain files to exist.');

        $violations = [];
        foreach ($domainFiles as $path) {
            $source = file_get_contents($path);
            self::assertNotFalse($source, 'Could not read '.$path);

            if (str_contains($source, 'Illuminate\\Database\\') || str_contains($source, 'Illuminate\\Http\\')) {
                $violations[] = $this->relativePath($path);
            }
        }

        self::assertSame(
            [],
            $violations,
            'Domain files must not depend on Illuminate Database or HTTP infrastructure: '.implode(', ', $violations),
        );
    }

    #[Test]
    public function modules_do_not_depend_on_other_modules_internals(): void
    {
        $moduleFiles = $this->modulePhpFiles();
        self::assertNotEmpty($moduleFiles, 'Expected module source files to exist.');

        $violations = [];
        foreach ($moduleFiles as $path) {
            $source = file_get_contents($path);
            self::assertNotFalse($source, 'Could not read '.$path);

            if (str_contains($source, 'App\\Http\\Controllers\\')) {
                $violations[] = $this->relativePath($path);
            }
        }

        self::assertSame(
            [],
            $violations,
            'Modules must not depend directly on HTTP controllers: '.implode(', ', $violations),
        );
    }

    /**
     * @return list<string>
     */
    private function modulePhpFiles(): array
    {
        $directory = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Modules';
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function relativePath(string $path): string
    {
        return ltrim(str_replace(dirname(__DIR__, 2), '', $path), DIRECTORY_SEPARATOR);
    }


    #[Test]
    public function canonical_context_inventory_and_charters_are_complete(): void
    {
        $root = dirname(__DIR__, 2);
        $master = file_get_contents($root.DIRECTORY_SEPARATOR.'MASTER_CONTEXT.md');
        $ownership = file_get_contents($root.DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'context-ownership-and-charters.md');

        self::assertNotFalse($master);
        self::assertNotFalse($ownership);

        preg_match_all('/^\d+\. \*\*(.+?)\*\* —/m', $master, $matches);
        $expected = [
            'Identity', 'Content', 'Website Builder', 'Experience', 'Commerce', 'CRM',
            'Inventory', 'Logistics', 'Business Rules', 'Workflow', 'Automation',
            'Payment', 'Document', 'Notification', 'Messaging', 'Asset', 'Search',
            'Analytics', 'AI Operations', 'Scheduling', 'Integration', 'Subscription',
        ];

        self::assertSame($expected, $matches[1]);
        self::assertCount(22, $matches[1]);

        foreach ($expected as $index => $context) {
            self::assertStringContainsString('### '.($index + 1).'. '.$context, $ownership);
        }
    }

    #[Test]
    public function migration_tables_have_one_registered_owner(): void
    {
        $root = dirname(__DIR__, 2);
        $ownership = file_get_contents($root.DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'context-ownership-and-charters.md');
        self::assertNotFalse($ownership);

        $section = strstr($ownership, '## 2. Current persistence ownership register');
        self::assertNotFalse($section);
        $section = strstr($section, '## 3. Settings and URL resolution', true);
        self::assertNotFalse($section);

        $registered = [];
        $tick = chr(96);
        preg_match_all('/^\\| (.+?) \\| (Identity|Content|Website Builder|Experience|Commerce|CRM|Inventory|Logistics|Business Rules|Workflow|Automation|Payment|Document|Notification|Messaging|Asset|Search|Analytics|AI Operations|Scheduling|Integration|Subscription|Platform Infrastructure) \\|/m', $section, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            preg_match_all('/'.$tick.'([^'.$tick.']+)'.$tick.'/', $row[1], $tables);
            foreach ($tables[1] as $table) {
                self::assertArrayNotHasKey($table, $registered, 'Duplicate table registration: '.$table);
                $registered[$table] = $row[2];
            }
        }

        $directory = $root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';
        $migrations = glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: [];
        self::assertNotEmpty($migrations, 'Expected migration files to exist.');
        $missing = [];
        foreach ($migrations as $migration) {
            $source = file_get_contents($migration);
            self::assertNotFalse($source);
            preg_match_all("~Schema::(?:create|table|dropIfExists|drop)\\(\\s*'([a-zA-Z0-9_]+)'~", $source, $matches);
            preg_match_all("~createSettingsTable\\(\\s*'([a-zA-Z0-9_]+)'~", $source, $dynamicMatches);
            foreach (array_merge($matches[1], $dynamicMatches[1]) as $table) {
                if (! isset($registered[$table])) {
                    $missing[] = basename($migration).': '.$table;
                }
            }
        }

        self::assertSame([], $missing, 'Tables missing from ownership register: '.implode(', ', $missing));
    }

    #[Test]
    public function every_api_controller_has_an_explicit_context_owner(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = file_get_contents($root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'routes'.DIRECTORY_SEPARATOR.'api.php');
        $ownership = file_get_contents($root.DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'context-ownership-and-charters.md');
        self::assertNotFalse($routes);
        self::assertNotFalse($ownership);

        preg_match_all('/^use App\\\\Http\\\\Controllers\\\\[^;]*\\\\([A-Za-z0-9_]+);/m', $routes, $imports);
        self::assertNotEmpty($imports[1]);

        $map = strstr($ownership, '## 5. API/controller ownership map');
        self::assertNotFalse($map);
        $map = strstr($map, '## 6. Job, command, event and migration ownership', true);
        self::assertNotFalse($map);

        $owners = [];
        preg_match_all('/^\\| (.+?) \\| ([A-Za-z ]+) \\|/m', $map, $rows, PREG_SET_ORDER);
        foreach ($rows as $row) {
            foreach (explode(',', $row[1]) as $controller) {
                $controller = trim($controller);
                if ($controller !== 'Controller' && $controller !== '') {
                    $owners[$controller] = trim($row[2]);
                }
            }
        }

        $missing = [];
        foreach (array_unique($imports[1]) as $controller) {
            if (! isset($owners[$controller]) || $owners[$controller] === '') {
                $missing[] = $controller;
            }
        }

        self::assertSame([], $missing, 'API controllers without an explicit Context owner: '.implode(', ', $missing));
        self::assertSame(136, preg_match_all('/Route::(?:get|post|put|patch|delete|any|match)\\s*\\(/', $routes), 'API route inventory changed; refresh the architecture audit.');
    }

    #[Test]
    public function modules_do_not_import_another_contexts_persistence_internals(): void
    {
        $violations = [];
        foreach ($this->modulePhpFiles() as $path) {
            $source = file_get_contents($path);
            self::assertNotFalse($source);

            if (! preg_match('/^namespace Modules\\\\([A-Za-z0-9_]+);/m', $source, $ownerMatch)) {
                continue;
            }

            $owner = $ownerMatch[1];
            preg_match_all('/^use Modules\\\\([A-Za-z0-9_]+)\\\\Infrastructure\\\\Persistence\\\\/m', $source, $imports);
            foreach (array_unique($imports[1]) as $dependency) {
                if ($dependency !== $owner) {
                    $violations[] = $this->relativePath($path).' imports persistence internals from '.$dependency;
                }
            }
        }

        self::assertSame([], $violations, 'Cross-context persistence imports are forbidden: '.implode('; ', $violations));
    }

    #[Test]
    public function every_application_job_and_event_bus_command_has_an_explicit_owner(): void
    {
        $root = dirname(__DIR__, 2);
        $ownership = file_get_contents($root.DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'context-ownership-and-charters.md');
        self::assertNotFalse($ownership);

        $jobsDirectory = $root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Jobs';
        $jobFiles = glob($jobsDirectory.DIRECTORY_SEPARATOR.'*.php') ?: [];
        $missing = [];
        foreach ($jobFiles as $job) {
            $name = basename($job, '.php');
            $owner = null;
            foreach (preg_split('/\\R/', $ownership) ?: [] as $line) {
                if (str_contains($line, '`'.$name.'`') && str_contains($line, '→')) {
                    $ownerText = trim(explode('→', $line, 2)[1]);
                    $owner = trim(explode(';', $ownerText, 2)[0]);
                    $owner = rtrim($owner, '.');
                    break;
                }
            }

            if ($owner === null || $owner === '') {
                $missing[] = $name;
            }
        }
        self::assertSame([], $missing, 'Jobs without an explicit Context owner: '.implode(', ', $missing));

        $commandsDirectory = $root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Console'.DIRECTORY_SEPARATOR.'Commands';
        $commandFiles = glob($commandsDirectory.DIRECTORY_SEPARATOR.'*.php') ?: [];
        $unownedCommands = [];
        foreach ($commandFiles as $commandFile) {
            $name = basename($commandFile, '.php');
            $hasOwner = false;
            foreach (preg_split('/\\R/', $ownership) ?: [] as $line) {
                if (str_contains($line, '`'.$name.'`') && str_contains($line, '→')) {
                    $hasOwner = true;
                    break;
                }
            }
            if (! $hasOwner) {
                $unownedCommands[] = $name;
            }
        }
        self::assertSame([], $unownedCommands, 'Console command classes without an explicit owner: '.implode(', ', $unownedCommands));

        $consoleRoutes = file_get_contents($root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'routes'.DIRECTORY_SEPARATOR.'console.php');
        self::assertNotFalse($consoleRoutes);
        self::assertStringContainsString("Artisan::command('event-bus:relay", $consoleRoutes);
        self::assertStringContainsString("Schedule::command('event-bus:relay", $consoleRoutes);
        self::assertStringContainsString('event-bus:relay', $ownership);
        self::assertStringContainsString('OutboxRelay', $ownership);
    }


    #[Test]
    public function domain_layers_are_framework_independent_and_context_local(): void
    {
        $violations = [];

        foreach ($this->modulePhpFiles() as $path) {
            if (! str_contains($path, DIRECTORY_SEPARATOR.'Domain'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $source = file_get_contents($path);
            self::assertNotFalse($source, 'Could not read '.$path);

            if (
                str_contains($source, 'Illuminate\\')
                || preg_match('/\bnow\s*\(/', $source) === 1
                || str_contains($source, 'App\\Models\\')
            ) {
                $violations[] = $this->relativePath($path).' depends on framework/runtime code';
            }

            if (! preg_match('/^namespace Modules\\\\([A-Za-z0-9_]+)\\\\Domain(?:\\\\|;)/m', $source, $ownerMatch)) {
                continue;
            }

            $owner = $ownerMatch[1];
            preg_match_all('/^use Modules\\\\([A-Za-z0-9_]+)\\\\Domain\\\\/m', $source, $imports);
            foreach (array_unique($imports[1]) as $dependency) {
                if ($dependency !== $owner) {
                    $violations[] = $this->relativePath($path).' imports '.$dependency.' domain internals';
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'Domain code must remain framework-independent and context-local: '.implode('; ', $violations),
        );
    }


    #[Test]
    public function identity_does_not_query_content_owned_data_or_depend_on_content_application_services(): void
    {
        $root = dirname(__DIR__, 2);
        $violations = [];

        foreach ($this->modulePhpFiles() as $path) {
            if (! str_contains($path, DIRECTORY_SEPARATOR.'Modules'.DIRECTORY_SEPARATOR.'Identity'.DIRECTORY_SEPARATOR.'Application'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $source = file_get_contents($path);
            self::assertNotFalse($source);
            if (str_contains($source, 'Modules\\Content\\Application\\')
                || str_contains($source, "DB::table('content_pages')") || str_contains($source, "DB::table('content_comments')")) {
                $violations[] = $this->relativePath($path).' reaches into Content implementation or persistence';
            }
        }

        $controllerPath = $root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Http'.DIRECTORY_SEPARATOR.'Controllers'.DIRECTORY_SEPARATOR.'Identity'.DIRECTORY_SEPARATOR.'UserManagementController.php';
        $controller = file_get_contents($controllerPath);
        self::assertNotFalse($controller);
        if (str_contains($controller, "DB::table('content_pages')") || str_contains($controller, "DB::table('content_comments')")) {
            $violations[] = 'UserManagementController queries Content-owned tables directly';
        }

        self::assertSame([], $violations, 'Identity must use Content integration contracts: '.implode('; ', $violations));
    }

    #[Test]
    public function application_layers_use_integration_contracts_for_cross_module_dependencies(): void
    {
        $violations = [];

        foreach ($this->modulePhpFiles() as $path) {
            if (! str_contains($path, DIRECTORY_SEPARATOR.'Application'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $source = file_get_contents($path);
            self::assertNotFalse($source, 'Could not read '.$path);

            if (! preg_match('/^namespace Modules\\\\([A-Za-z0-9_]+)\\\\/m', $source, $ownerMatch)) {
                continue;
            }

            $owner = $ownerMatch[1];
            preg_match_all('/^use Modules\\\\([A-Za-z0-9_]+)\\\\Application\\\\/m', $source, $imports);
            foreach (array_unique($imports[1]) as $dependency) {
                if ($dependency !== $owner) {
                    $violations[] = $this->relativePath($path).' imports '.$dependency.' Application internals; use an Integration contract.';
                }
            }
        }

        self::assertSame(
            [],
            $violations,
            'Cross-module Application dependencies must use Integration contracts: '.implode('; ', $violations),
        );
    }

    #[Test]
    public function content_page_lifecycle_use_cases_do_not_access_persistence_tables_directly(): void
    {
        $root = dirname(__DIR__, 2);
        $directory = $root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'Modules'.DIRECTORY_SEPARATOR.'Content'.DIRECTORY_SEPARATOR.'Application'.DIRECTORY_SEPARATOR.'Page';
        $useCases = ['SaveContentPage.php', 'SubmitContentPage.php', 'ReviewContentPage.php', 'DeleteContentPage.php'];
        $violations = [];

        foreach ($useCases as $name) {
            $path = $directory.DIRECTORY_SEPARATOR.$name;
            $source = file_get_contents($path);
            self::assertNotFalse($source, 'Could not read '.$path);

            if (preg_match('/DB::table\\s*\\(/', $source) === 1) {
                $violations[] = $name;
            }
        }

        self::assertSame(
            [],
            $violations,
            'Content page lifecycle use cases must perform persistence through ContentPageRepository: '.implode(', ', $violations),
        );
    }

    #[Test]
    public function content_uses_identity_lookup_contract_instead_of_identity_table_queries(): void
    {
        $violations = [];

        foreach ($this->modulePhpFiles() as $path) {
            if (
                ! str_contains($path, DIRECTORY_SEPARATOR.'Modules'.DIRECTORY_SEPARATOR.'Content'.DIRECTORY_SEPARATOR.'Application'.DIRECTORY_SEPARATOR)
                && ! str_contains($path, DIRECTORY_SEPARATOR.'Modules'.DIRECTORY_SEPARATOR.'Content'.DIRECTORY_SEPARATOR.'Infrastructure'.DIRECTORY_SEPARATOR.'Persistence'.DIRECTORY_SEPARATOR)
            ) {
                continue;
            }

            $source = file_get_contents($path);
            self::assertNotFalse($source, 'Could not read '.$path);

            if (
                str_contains($source, "DB::table('users')")
                || str_contains($source, "join('users'")
                || str_contains($source, 'leftJoin(\'users\'')
            ) {
                $violations[] = $this->relativePath($path).' queries Identity-owned users directly';
            }
        }

        self::assertSame(
            [],
            $violations,
            'Content must use the Identity user lookup integration contract: '.implode('; ', $violations),
        );
    }

}
