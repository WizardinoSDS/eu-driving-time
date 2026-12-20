<?php

namespace EuDrivingTime\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Package hygiene: the published sources must stay free of non-English text and of any trace of
 * the project the engine was extracted from. It also keeps the engine decoupled from any framework:
 * no Laravel namespaces or helpers may creep back into the routing primitives.
 *
 * This file is excluded from the scan, because it has to spell out the forbidden patterns.
 */
class PackageHygieneTest extends TestCase
{
    /**
     * Patterns that must never appear anywhere in the scanned files.
     *
     * @var array<string, string>
     */
    private const FORBIDDEN = [
        'Romanian diacritic' => '/[ăâîșțşţĂÂÎȘȚŞŢ]/u',
        'host project namespace (Modules)' => '/Modules\\\\/',
        'Laravel namespace (Illuminate)' => '/Illuminate\\\\/',
        'Laravel collect() helper' => '/collect\(/',
    ];

    /**
     * Names of the host project and of its private customers. They are assembled from fragments, so
     * that this public file does not spell them out itself.
     *
     * @return array<string, string>
     */
    private function privateNamePatterns(): array
    {
        return [
            'host project name' => '/'.implode('', ['w', 'z', 'd']).'/i',
            'private customer name (1)' => '/'.implode('', ['Gal', 'ileo']).'/',
            'private customer name (2)' => '/'.implode('', ['Fil', 'ip']).'/',
        ];
    }

    /**
     * Diacritic-free Romanian words, for text that lost its diacritics somewhere along the way.
     *
     * @var array<string, string>
     */
    private const ROMANIAN_WORDS = [
        'pe loc' => '/\bpe loc\b/i',
        'rampa' => '/\brampa\b/i',
        'odihna' => '/\bodihna\b/i',
        'sofer' => '/\bsofer\b/i',
        'camion' => '/\bcamion\b/i',
    ];

    #[Test]
    public function no_romanian_text_or_host_project_references_ship(): void
    {
        $this->assertSame([], $this->violations(self::FORBIDDEN + $this->privateNamePatterns()), $this->report('forbidden content'));
    }

    #[Test]
    public function no_diacritic_free_romanian_words_ship(): void
    {
        $this->assertSame([], $this->violations(self::ROMANIAN_WORDS), $this->report('Romanian words'));
    }

    #[Test]
    public function the_scan_actually_covers_the_package(): void
    {
        $files = array_map(fn (string $path): string => substr($path, strlen($this->root()) + 1), $this->scannedFiles());

        $this->assertContains('src/Simulator.php', $files);
        $this->assertContains('README.md', $files);
        $this->assertContains('examples/osrm.php', $files);
        $this->assertNotContains('tests/PackageHygieneTest.php', $files);
    }

    /**
     * @param  array<string, string>  $patterns  Label => regular expression
     * @return list<string> One "file:line  label" entry per offending line
     */
    private function violations(array $patterns): array
    {
        $found = [];

        foreach ($this->scannedFiles() as $path) {
            $relative = substr($path, strlen($this->root()) + 1);

            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
                foreach ($patterns as $label => $pattern) {
                    if (preg_match($pattern, $line) === 1) {
                        $found[] = $relative.':'.($index + 1).'  '.$label;
                    }
                }
            }
        }

        return $found;
    }

    private function report(string $what): string
    {
        return "Found {$what} in the published sources (file:line):";
    }

    private function root(): string
    {
        return dirname(__DIR__);
    }

    /**
     * @return list<string> Absolute paths of every file under src/, tests/, examples/ plus README.md
     */
    private function scannedFiles(): array
    {
        $files = [];

        foreach (['src', 'tests', 'examples'] as $directory) {
            $base = $this->root().'/'.$directory;

            if (! is_dir($base)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getRealPath() !== __FILE__) {
                    $files[] = $file->getPathname();
                }
            }
        }

        $readme = $this->root().'/README.md';

        if (is_file($readme)) {
            $files[] = $readme;
        }

        sort($files);

        return $files;
    }
}
