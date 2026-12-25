<?php

namespace Tests\Feature\Providers;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

class PersistentDatabaseConnectionTest extends TestCase
{
    private const PROBE_CONNECTION = 'persistent_probe';

    protected function tearDown(): void
    {
        unset($_ENV['DB_PERSISTENT'], $_SERVER['DB_PERSISTENT']);

        parent::tearDown();
    }

    public function test_the_mysql_connection_is_not_persistent_by_default(): void
    {
        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, $this->mysqlOptionsWithPersistentValue(null));
    }

    public function test_db_persistent_false_leaves_the_mysql_connection_not_persistent(): void
    {
        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, $this->mysqlOptionsWithPersistentValue('false'));
    }

    public function test_db_persistent_true_makes_the_mysql_connection_persistent(): void
    {
        $this->assertTrue($this->mysqlOptionsWithPersistentValue('true')[PDO::ATTR_PERSISTENT]);
    }

    public function test_a_persistent_connection_opens_and_answers_queries(): void
    {
        $testing = config('database.connections.mysql_testing');
        $testing['options'][PDO::ATTR_PERSISTENT] = true;
        config(['database.connections.'.self::PROBE_CONNECTION => $testing]);

        $connection = DB::connection(self::PROBE_CONNECTION);

        $this->assertTrue($connection->getPdo()->getAttribute(PDO::ATTR_PERSISTENT));
        $this->assertSame(1, (int) $connection->selectOne('select 1 as answer')->answer);

        DB::purge(self::PROBE_CONNECTION);
    }

    private function mysqlOptionsWithPersistentValue(?string $value): array
    {
        unset($_ENV['DB_PERSISTENT'], $_SERVER['DB_PERSISTENT']);

        if ($value !== null) {
            $_ENV['DB_PERSISTENT'] = $value;
            $_SERVER['DB_PERSISTENT'] = $value;
        }

        return (require config_path('database.php'))['connections']['mysql']['options'];
    }
}
