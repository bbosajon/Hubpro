<?php

namespace Tests\Feature\Api\Support;

use Dotenv\Dotenv;
use PDO;
use PDOException;

final class TestDatabase
{
    private static ?array $environment = null;

    public static function basePath(): string
    {
        return dirname(__DIR__, 4);
    }

    public static function sourceDatabase(): string
    {
        return self::env('SNAPSHOT_SOURCE_DB') ?: (self::env('DB_DATABASE') ?: 'forge');
    }

    public static function testDatabase(): string
    {
        return self::env('SNAPSHOT_TEST_DB') ?: self::sourceDatabase().'_snapshot_test';
    }

    public static function connection(): array
    {
        return [
            'host' => self::env('DB_HOST') ?: '127.0.0.1',
            'port' => self::env('DB_PORT') ?: '3306',
            'socket' => self::env('DB_SOCKET') ?: '',
            'username' => self::env('DB_USERNAME') ?: 'root',
            'password' => self::env('DB_PASSWORD') ?: '',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function testDatabaseEnvironment(): array
    {
        return [
            'DB_CONNECTION' => 'mysql_testing',
            'DB_TEST_DATABASE' => self::testDatabase(),
        ];
    }

    public static function unavailableReason(): ?string
    {
        $database = self::testDatabase();

        try {
            $connection = self::pdo($database);
        } catch (PDOException $exception) {
            return sprintf(
                'Snapshot database "%s" is not reachable (%s). Run: php tests/bootstrap/import_snapshot_db.php',
                $database,
                $exception->getMessage()
            );
        }

        $tables = (int) $connection->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '.$connection->quote($database))->fetchColumn();

        if ($tables === 0) {
            return sprintf(
                'Snapshot database "%s" is empty. Run: php tests/bootstrap/import_snapshot_db.php',
                $database
            );
        }

        return null;
    }

    public static function pdo(?string $database = null): PDO
    {
        $connection = self::connection();

        $dsn = $connection['socket'] !== ''
            ? 'mysql:unix_socket='.$connection['socket']
            : 'mysql:host='.$connection['host'].';port='.$connection['port'];

        if ($database !== null) {
            $dsn .= ';dbname='.$database;
        }

        return new PDO($dsn, $connection['username'], $connection['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }

    public static function env(string $key): ?string
    {
        if (self::$environment === null) {
            self::$environment = Dotenv::createArrayBacked(self::basePath())->safeLoad();
        }

        $value = getenv($key);

        if ($value === false || $value === '') {
            $value = self::$environment[$key] ?? null;
        }

        return $value === null ? null : (string) $value;
    }
}
