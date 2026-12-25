<?php

namespace Tests\Unit\Blade;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class BladeHygieneBaselineTest extends TestCase
{
    private const SKIPPED_DIRECTORIES = ['vendor', 'node_modules', 'storage', 'public'];

    private const MULTI_LINE_PHP_PATTERN = '/@php(?!\s*\()(?:(?!@endphp)[^\n])*\n/';

    private const RAW_PHP_PATTERN = '/<\?php/';

    private const TRANSLATE_REQUEST_PATTERN = '/translate\(\s*request\(/';

    private static ?array $files = null;

    public function test_blade_files_carry_no_comments(): void
    {
        $allowed = $this->baseline()['allowed_comment_patterns'];
        $offenders = [];

        foreach ($this->bladeFiles() as $path => $contents) {
            $remaining = $contents;

            foreach ($allowed as $entry) {
                $remaining = str_replace($entry['pattern'], '', $remaining);
            }

            if (str_contains($remaining, '{{--') || str_contains($remaining, '<!--')) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, "Blade comments found:\n".implode("\n", $offenders));
    }

    public function test_multi_line_php_blocks_and_raw_php_tags_stay_within_baseline(): void
    {
        $baseline = $this->baseline()['buckets'];
        $current = [];

        foreach ($this->bladeFiles() as $path => $contents) {
            $bucket = $this->bucketFor(path: $path);
            $current[$bucket]['multi_line_php'] = ($current[$bucket]['multi_line_php'] ?? 0)
                + preg_match_all(self::MULTI_LINE_PHP_PATTERN, $contents);
            $current[$bucket]['raw_php'] = ($current[$bucket]['raw_php'] ?? 0)
                + preg_match_all(self::RAW_PHP_PATTERN, $contents);
        }

        $exceeded = [];

        foreach ($current as $bucket => $counts) {
            foreach (['multi_line_php', 'raw_php'] as $metric) {
                $allowedCount = $baseline[$bucket][$metric] ?? 0;

                if ($counts[$metric] > $allowedCount) {
                    $exceeded[] = "{$bucket} {$metric}: {$counts[$metric]} > baseline {$allowedCount}";
                }
            }
        }

        $this->assertSame([], $exceeded, "Blade logic above baseline:\n".implode("\n", $exceeded));
    }

    public function test_no_translate_call_wraps_request(): void
    {
        $allowed = $this->baseline()['allowed_translate_request'];
        $offenders = [];

        foreach ($this->bladeFiles() as $path => $contents) {
            $count = preg_match_all(self::TRANSLATE_REQUEST_PATTERN, $contents);

            if ($count > ($allowed[$path]['count'] ?? 0)) {
                $offenders[] = "{$path}: {$count}";
            }
        }

        $this->assertSame([], $offenders, "translate(request(...)) sites found:\n".implode("\n", $offenders));
    }

    private function baseline(): array
    {
        return json_decode(file_get_contents(__DIR__.'/hygiene-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function bucketFor(string $path): string
    {
        $segments = explode('/', $path);

        if ($segments[0] === 'Modules') {
            return 'Modules/'.$segments[1];
        }

        return $segments[1] === 'themes' ? 'resources/themes' : 'resources/views';
    }

    private function bladeFiles(): array
    {
        if (self::$files !== null) {
            return self::$files;
        }

        $root = dirname(__DIR__, 3);
        self::$files = [];
        $ignoredFiles = $this->gitIgnoredFiles(root: $root);

        foreach (['resources', 'Modules'] as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root.'/'.$directory, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                $relative = substr($file->getPathname(), strlen($root) + 1);

                if (! str_ends_with($relative, '.blade.php') || isset($ignoredFiles[$relative]) || $this->isSkipped(relative: $relative)) {
                    continue;
                }

                self::$files[$relative] = file_get_contents($file->getPathname());
            }
        }

        ksort(self::$files);

        return self::$files;
    }

    private function gitIgnoredFiles(string $root): array
    {
        $output = (string) shell_exec('git -C '.escapeshellarg($root).' ls-files --others --ignored --exclude-standard -- resources Modules 2>/dev/null');

        return array_flip(array_filter(explode("\n", $output)));
    }

    private function isSkipped(string $relative): bool
    {
        return count(array_intersect(explode('/', $relative), self::SKIPPED_DIRECTORIES)) > 0;
    }
}
