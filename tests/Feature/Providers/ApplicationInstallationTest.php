<?php

namespace Tests\Feature\Providers;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class ApplicationInstallationTest extends TestCase
{
    private const INSTALLED_CACHE_KEY = '_schema_has_business_settings';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget(self::INSTALLED_CACHE_KEY);
    }

    private function detect(mixed $installFlag = null, bool $hasEnvironmentFile = true, mixed $databaseName = '6valley'): bool
    {
        return detectApplicationInstallation(
            installFlag: $installFlag,
            hasEnvironmentFile: $hasEnvironmentFile,
            databaseName: $databaseName,
        );
    }

    private function unreachableDatabaseException(): QueryException
    {
        return new QueryException(
            connectionName: 'mysql',
            sql: 'select exists (select 1 from information_schema.tables)',
            bindings: [],
            previous: new PDOException('SQLSTATE[HY000] [2002] Connection refused'),
        );
    }

    public function test_install_flag_true_is_installed_without_a_database_probe(): void
    {
        Schema::shouldReceive('hasTable')->never();

        $this->assertTrue($this->detect(installFlag: 'true'));
        $this->assertTrue($this->detect(installFlag: 'true', hasEnvironmentFile: false, databaseName: null));
        $this->assertNull(Cache::get(self::INSTALLED_CACHE_KEY));
    }

    public function test_install_flag_false_is_not_installed_even_with_tables_present(): void
    {
        Schema::shouldReceive('hasTable')->never();

        Cache::put(self::INSTALLED_CACHE_KEY, true, 60);

        $this->assertFalse($this->detect(installFlag: 'false'));
    }

    public function test_install_flag_false_ignores_a_reachable_installed_database(): void
    {
        $this->assertTrue(Schema::hasTable('business_settings'));

        $this->assertFalse($this->detect(installFlag: 'false'));
    }

    public function test_absent_flag_with_business_settings_table_is_installed_and_cached(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('business_settings')->andReturn(true);

        $this->assertTrue($this->detect());
        $this->assertTrue(Cache::get(self::INSTALLED_CACHE_KEY));
    }

    public function test_absent_flag_against_the_real_installed_database_is_installed(): void
    {
        $this->assertTrue($this->detect());
    }

    public function test_absent_flag_with_empty_database_is_not_installed_and_not_cached(): void
    {
        Schema::shouldReceive('hasTable')->once()->with('business_settings')->andReturn(false);

        $this->assertFalse($this->detect());
        $this->assertNull(Cache::get(self::INSTALLED_CACHE_KEY));
    }

    public function test_absent_flag_with_unreachable_database_fails_closed_as_installed(): void
    {
        Schema::shouldReceive('hasTable')->once()->andThrow($this->unreachableDatabaseException());

        $this->assertTrue($this->detect());
        $this->assertNull(Cache::get(self::INSTALLED_CACHE_KEY));
    }

    public function test_absent_flag_with_any_probe_failure_fails_closed_as_installed(): void
    {
        Schema::shouldReceive('hasTable')->once()->andThrow(new RuntimeException('driver missing'));

        $this->assertTrue($this->detect());
    }

    public function test_missing_environment_file_is_not_installed_without_a_probe(): void
    {
        Schema::shouldReceive('hasTable')->never();

        $this->assertFalse($this->detect(hasEnvironmentFile: false));
    }

    public function test_empty_database_name_is_not_installed_without_a_probe(): void
    {
        Schema::shouldReceive('hasTable')->never();

        $this->assertFalse($this->detect(databaseName: null));
        $this->assertFalse($this->detect(databaseName: ''));
    }

    public function test_cached_installation_skips_the_probe(): void
    {
        Cache::put(self::INSTALLED_CACHE_KEY, true, 60);
        Schema::shouldReceive('hasTable')->never();

        $this->assertTrue($this->detect());
    }

    public function test_cached_false_is_never_trusted(): void
    {
        Cache::put(self::INSTALLED_CACHE_KEY, false, 60);
        Schema::shouldReceive('hasTable')->once()->andReturn(true);

        $this->assertTrue($this->detect());
    }

    public function test_unavailable_cache_store_falls_back_to_the_probe(): void
    {
        Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('redis down'));
        Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('redis down'));
        Schema::shouldReceive('hasTable')->once()->andReturn(true);

        $this->assertTrue($this->detect());
    }

    public function test_unavailable_cache_store_and_empty_database_is_not_installed(): void
    {
        Cache::shouldReceive('get')->once()->andThrow(new RuntimeException('redis down'));
        Cache::shouldReceive('put')->never();
        Schema::shouldReceive('hasTable')->once()->andReturn(false);

        $this->assertFalse($this->detect());
    }
}
