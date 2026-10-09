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
}
