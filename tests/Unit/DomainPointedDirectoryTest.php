<?php

namespace Tests\Unit;

use App\Support\DomainPointedDirectory;
use PHPUnit\Framework\TestCase;

class DomainPointedDirectoryTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->basePath = sys_get_temp_dir().'/domain-pointed-'.bin2hex(random_bytes(6));
        mkdir($this->basePath.'/bootstrap/cache', 0777, true);
    }

    protected function tearDown(): void
    {
        $files = array_filter([...glob($this->basePath.'/bootstrap/cache/*') ?: [], $this->basePath.'/.env'], is_file(...));
        array_map(unlink(...), $files);
        rmdir($this->basePath.'/bootstrap/cache');
        rmdir($this->basePath.'/bootstrap');
        rmdir($this->basePath);

        parent::tearDown();
    }

    public function test_console_uses_the_directory_a_root_pointed_web_request_recorded(): void
    {
        DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'root');

        $this->assertSame('root', DomainPointedDirectory::getConsoleDirectory(basePath: $this->basePath, runtimeValue: null));
    }

    public function test_recorded_directory_wins_over_a_stale_environment_file_value(): void
    {
        file_put_contents($this->basePath.'/.env', "DOMAIN_POINTED_DIRECTORY=public\n");
        DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'root');

        $this->assertSame('root', DomainPointedDirectory::getConsoleDirectory(basePath: $this->basePath, runtimeValue: null));
    }

    public function test_environment_file_value_is_used_before_any_web_request_recorded_one(): void
    {
        file_put_contents($this->basePath.'/.env', "DOMAIN_POINTED_DIRECTORY=root\n");

        $this->assertSame('root', DomainPointedDirectory::getConsoleDirectory(basePath: $this->basePath, runtimeValue: null));
    }

    public function test_public_is_the_default_when_nothing_is_recorded_or_configured(): void
    {
        $this->assertSame('public', DomainPointedDirectory::getConsoleDirectory(basePath: $this->basePath, runtimeValue: null));
    }

    public function test_runtime_value_wins_over_the_recorded_directory(): void
    {
        DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'root');

        $this->assertSame('public', DomainPointedDirectory::getConsoleDirectory(basePath: $this->basePath, runtimeValue: 'public'));
    }

    public function test_the_record_is_written_only_when_the_web_entry_point_changes(): void
    {
        $this->assertTrue(DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'root'));
        $this->assertFalse(DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'root'));
        $this->assertTrue(DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'public'));

        $this->assertSame('public', DomainPointedDirectory::getConsoleDirectory(basePath: $this->basePath, runtimeValue: null));
    }

    public function test_an_unknown_directory_is_never_recorded(): void
    {
        $this->assertFalse(DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: '../evil'));

        $this->assertSame([], glob($this->basePath.'/bootstrap/cache/*'));
    }

    public function test_the_record_is_removed_with_the_other_generated_bootstrap_cache_files(): void
    {
        DomainPointedDirectory::recordWebDirectory(basePath: $this->basePath, directory: 'root');

        $this->assertCount(1, glob($this->basePath.'/bootstrap/cache/*.php'));
    }
}
