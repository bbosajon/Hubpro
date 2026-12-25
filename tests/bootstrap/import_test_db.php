<?php

use Tests\Feature\Api\Support\TestDatabase;

const FULLTEXT_REBUILD_MAX_ROWS = 10000;

const TEST_PUSH_NOTIFICATION_KEY_PLACEHOLDER = 'Put your firebase server key here.';

function contract_env(string $key, ?string $default = null): ?string
{
    static $dotenv = null;
    $fromProcess = getenv($key);
    if ($fromProcess !== false && $fromProcess !== '') {
        return $fromProcess;
    }
    if ($dotenv === null) {
        $dotenv = [];
        $envFile = dirname(__DIR__, 2).'/.env';
        if (is_readable($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $dotenv[trim($k)] = trim($v, " \t\"'");
            }
        }
    }

    return $dotenv[$key] ?? $default;
}

function connect_contract_test_server(): mysqli
{
    $socket = (string) contract_env('DB_SOCKET', '');
    $user = contract_env('DB_USERNAME', 'root');
    $pass = contract_env('DB_PASSWORD', '');

    $mysqli = mysqli_init();
    if ($socket !== '') {
        $mysqli->real_connect('localhost', $user, $pass, '', null, $socket);
    } else {
        $mysqli->real_connect(contract_env('DB_HOST', '127.0.0.1'), $user, $pass, '', (int) contract_env('DB_PORT', '3306'));
    }

    return $mysqli;
}

function import_contract_test_db(): void
{
    $db = contract_env('DB_TEST_DATABASE', '6valley_test');
    $dump = dirname(__DIR__, 2).'/installation/backup/database.sql';

    $mysqli = connect_contract_test_server();
    $fresh = contract_env('FRESH_TEST_DB', '0') === '1';
    if ($fresh) {
        drop_contract_test_db(mysqli: $mysqli, database: $db);
    }

    $mysqli->query("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $mysqli->select_db($db);

    $hasSchema = (bool) $mysqli->query(
        "SELECT 1 FROM information_schema.tables WHERE table_schema='{$db}' AND table_name='business_settings' LIMIT 1"
    )->num_rows;

    if ($hasSchema && ! $fresh) {
        $mysqli->close();
        remove_contract_test_push_credentials();
        migrate_contract_test_db();
        rebuild_contract_test_fulltext_tables();

        return;
    }

    if (! is_readable($dump)) {
        throw new RuntimeException("Contract test dump not found at {$dump}");
    }

    $sql = "SET FOREIGN_KEY_CHECKS=0;\n".file_get_contents($dump)."\nSET FOREIGN_KEY_CHECKS=1;\n";
    if (! $mysqli->multi_query($sql)) {
        throw new RuntimeException('Dump import failed: '.$mysqli->error);
    }
    do {
        if ($result = $mysqli->store_result()) {
            $result->free();
        }
    } while ($mysqli->more_results() && $mysqli->next_result());

    if ($mysqli->error) {
        throw new RuntimeException('Dump import error: '.$mysqli->error);
    }
    $mysqli->close();

    remove_contract_test_push_credentials();
    migrate_contract_test_db();
    rebuild_contract_test_fulltext_tables();
}

function get_push_credential_test_databases(): array
{
    return array_values(array_unique([
        (string) contract_env('DB_TEST_DATABASE', '6valley_test'),
        TestDatabase::testDatabase(),
    ]));
}

function remove_contract_test_push_credentials(): void
{
    $mysqli = connect_contract_test_server();
    $placeholder = TEST_PUSH_NOTIFICATION_KEY_PLACEHOLDER;

    foreach (get_push_credential_test_databases() as $database) {
        $hasSettings = (bool) $mysqli->query(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = '."'".$mysqli->real_escape_string($database)."'"." AND table_name = 'business_settings' LIMIT 1"
        )->num_rows;

        if (! $hasSettings) {
            continue;
        }

        $statement = $mysqli->prepare('UPDATE `'.str_replace('`', '', $database)."`.business_settings SET value = ? WHERE type = 'push_notification_key'");
        $statement->bind_param('s', $placeholder);
        $statement->execute();
    }

    $mysqli->close();
}

function rebuild_contract_test_fulltext_tables(): void
{
    $database = contract_env('DB_TEST_DATABASE', '6valley_test');
    $mysqli = connect_contract_test_server();
    $mysqli->select_db($database);

    $tables = $mysqli->query(
        "SELECT DISTINCT s.table_name AS table_name FROM information_schema.statistics s
         JOIN information_schema.tables t ON t.table_schema = s.table_schema AND t.table_name = s.table_name
         WHERE s.table_schema = '{$database}' AND s.index_type = 'FULLTEXT' AND t.table_rows <= ".FULLTEXT_REBUILD_MAX_ROWS
    );

    foreach ($tables->fetch_all(MYSQLI_ASSOC) as $table) {
        $mysqli->query('OPTIMIZE TABLE `'.$table['table_name'].'`');
    }

    $mysqli->close();
}

function drop_contract_test_db(mysqli $mysqli, string $database): void
{
    $developmentDatabase = contract_env('DB_DATABASE');
    if ($developmentDatabase !== null && $developmentDatabase === $database) {
        throw new RuntimeException("Refusing to drop `{$database}`: DB_TEST_DATABASE equals DB_DATABASE.");
    }

    $mysqli->query("DROP DATABASE IF EXISTS `{$database}`");
}

function migration_storage_path(): string
{
    $path = sys_get_temp_dir().'/test-db-migrate-storage-'.bin2hex(random_bytes(6));

    foreach (['app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $directory) {
        mkdir($path.'/'.$directory, 0700, true);
    }

    return $path;
}

function remove_migration_storage(string $path): void
{
    if (! is_dir($path)) {
        return;
    }

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($entries as $entry) {
        $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }

    rmdir($path);
}

function migrate_contract_test_db(): void
{
    $basePath = dirname(__DIR__, 2);
    $database = contract_env('DB_TEST_DATABASE', '6valley_test');
    $storagePath = migration_storage_path();
    $environment = 'DB_DATABASE='.escapeshellarg($database).' LARAVEL_STORAGE_PATH='.escapeshellarg($storagePath).' ';

    $commands = [
        'migrate --database=mysql_testing --force',
        'module:migrate --all --database=mysql_testing --force',
        'products:rebuild-facet-counts',
    ];

    try {
        foreach ($commands as $command) {
            $full = $environment.escapeshellarg(PHP_BINARY).' artisan '.$command.' 2>&1';
            $output = [];
            $exitCode = 0;
            exec('cd '.escapeshellarg($basePath).' && '.$full, $output, $exitCode);
            if ($exitCode !== 0) {
                throw new RuntimeException(
                    "Test DB migration failed (`{$command}`):\n".implode("\n", $output)
                );
            }
        }
    } finally {
        remove_migration_storage(path: $storagePath);
    }
}

import_contract_test_db();
