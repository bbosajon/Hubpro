<?php

namespace Tests\Feature\Security;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class DependencyHygieneTest extends TestCase
{
    public function test_composer_json_has_no_unused_paypal_sdk(): void
    {
        $composer = json_decode(file_get_contents(dirname(__DIR__, 3).'/composer.json'), true);

        $this->assertArrayNotHasKey('paypal/rest-api-sdk-php', $composer['require']);
        $this->assertArrayNotHasKey('paypal/rest-api-sdk-php', $composer['require-dev'] ?? []);
    }

    public function test_composer_lock_has_no_paypal_sdk(): void
    {
        $lock = json_decode(file_get_contents(dirname(__DIR__, 3).'/composer.lock'), true);
        $names = array_column(array_merge($lock['packages'], $lock['packages-dev'] ?? []), 'name');

        $this->assertNotContains('paypal/rest-api-sdk-php', $names);
    }

    public function test_no_php_file_disables_peer_verification(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        foreach (['app', 'Modules'] as $directory) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                $path = $file->getPathname();

                if ($file->getExtension() !== 'php' || str_contains($path, '/vendor/') || str_contains($path, '/node_modules/')) {
                    continue;
                }

                if (preg_match('/CURLOPT_SSL_VERIFYPEER\s*(=>|,)\s*(false|0)/i', file_get_contents($path))) {
                    $offenders[] = substr($path, strlen($root) + 1);
                }
            }
        }

        $this->assertSame([], $offenders);
    }
}
