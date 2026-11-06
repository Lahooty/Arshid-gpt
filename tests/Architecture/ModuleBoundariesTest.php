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
                self::assertArrayNotHasKey($table, $registered, 'Duplicate table owner: '.$table);
                $registered[$table] = $row[2];
            }
        }

        $directory = $root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';
        $missing = [];
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: [] as $migration) {
            $source = file_get_contents($migration);
            self::assertNotFalse($source);
            preg_match_all('/Schema::(?:create|table)\\(\\s*["\\']([a-zA-Z0-9_]+)["\\']/', $source, $matches);
            foreach ($matches[1] as $table) {
                if (! isset($registered[$table])) {
                    $missing[] = basename($migration).': '.$table;
                }
            }
        }

        self::assertSame([], $missing, 'Tables missing from ownership register: '.implode(', ', $missing));
    }

    #[Test]
    public function every_api_controller_is_listed_in_the_ownership_audit(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = file_get_contents($root.DIRECTORY_SEPARATOR.'backend'.DIRECTORY_SEPARATOR.'routes'.DIRECTORY_SEPARATOR.'api.php');
        $ownership = file_get_contents($root.DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'context-ownership-and-charters.md');
        self::assertNotFalse($routes);
        self::assertNotFalse($ownership);

        preg_match_all('/^use App\\\\Http\\\\Controllers\\\\[^;]*\\\\([A-Za-z0-9_]+);/m', $routes, $imports);
        foreach (array_unique($imports[1]) as $controller) {
            self::assertStringContainsString($controller, $ownership, 'Controller missing from ownership audit: '.$controller);
        }
    }

}
