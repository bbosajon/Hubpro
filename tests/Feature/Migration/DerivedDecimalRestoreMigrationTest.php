<?php

namespace Tests\Feature\Migration;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\RunsMigrationSteps;
use Tests\TestCase;

class DerivedDecimalRestoreMigrationTest extends TestCase
{
    use RunsMigrationSteps;

    private const MONEY_MIGRATION = 'database/migrations/2026_10_17_100200_convert_money_and_key_column_types.php';

    private const THROWAWAY_PREFIX = 'regen_dump_restore_';

    private const CONNECTION = 'derived_decimal_restore';

    private string $database;

    private string $originalConnection;

    public static function migrations(): array
    {
        return [
            'product rating average' => [
                'database/migrations/2026_10_17_100200_convert_money_and_key_column_types.php',
                'restoreRatingAverageScale',
                'products',
                'rating_avg',
                'decimal(3,2)',
                ['4.999', '-1', '7'],
                ['4.99', '0.00', '5.00'],
            ],
            'wholesale discount percentage' => [
                'Modules/Wholesale/database/migrations/2026_10_19_190100_add_price_drop_columns_and_refresh_discounts.php',
                'restoreDiscountPercentageScale',
                'products_wholesale',
                'discount_percentage',
                'decimal(8,2)',
                ['100.004', '-3', '250'],
                ['100.00', '0.00', '100.00'],
            ],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = (string) config('database.default');
        $this->database = self::THROWAWAY_PREFIX.getmypid().'_'.bin2hex(random_bytes(3));

        DB::statement("CREATE DATABASE `{$this->database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        config([
            'database.connections.'.self::CONNECTION => array_merge(config('database.connections.'.$this->originalConnection), ['database' => $this->database]),
            'database.default' => self::CONNECTION,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);
        config(['database.default' => $this->originalConnection]);
        DB::statement("DROP DATABASE IF EXISTS `{$this->database}`");

        parent::tearDown();
    }

    #[DataProvider('migrations')]
    public function test_up_clamps_the_stored_values_and_restores_the_type(string $migrationFile, string $restoreStep, string $table, string $column, string $restoredType, array $storedValues, array $expectedValues): void
    {
        $this->createWideTable(table: $table, column: $column, values: $storedValues);

        $this->runMigrationStep(migrationPath: $migrationFile, step: $restoreStep);

        $this->assertSame($restoredType, $this->columnType(table: $table, column: $column));
        $this->assertSame($expectedValues, $this->storedValues(table: $table, column: $column));
        $this->assertContains($table.'_'.$column.'_index', array_column(Schema::getIndexes($table), 'name'));
    }

    #[DataProvider('migrations')]
    public function test_a_second_up_changes_nothing(string $migrationFile, string $restoreStep, string $table, string $column, string $restoredType, array $storedValues, array $expectedValues): void
    {
        $this->createWideTable(table: $table, column: $column, values: $storedValues);
        $this->runMigrationStep(migrationPath: $migrationFile, step: $restoreStep);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->runMigrationStep(migrationPath: $migrationFile, step: $restoreStep);
        $writes = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => preg_match('/^\s*(update|alter)\b/i', $sql) === 1);
        DB::disableQueryLog();

        $this->assertSame([], array_values($writes));
        $this->assertSame($restoredType, $this->columnType(table: $table, column: $column));
        $this->assertSame($expectedValues, $this->storedValues(table: $table, column: $column));
    }

    #[DataProvider('migrations')]
    public function test_the_money_conversion_leaves_the_column_at_its_own_scale(string $migrationFile, string $restoreStep, string $table, string $column, string $restoredType): void
    {
        DB::statement("CREATE TABLE `{$table}` (`id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `{$column}` {$restoredType} NOT NULL DEFAULT 0, `amount` decimal(40,20) NOT NULL DEFAULT 0) ENGINE=InnoDB");

        $convertedColumns = array_column($this->runMigrationStep(migrationPath: self::MONEY_MIGRATION, step: 'decimalColumnsToConvert'), 'column_name');

        $this->assertNotContains($column, $convertedColumns);
        $this->assertContains('amount', $convertedColumns);
    }

    #[DataProvider('migrations')]
    public function test_a_missing_table_is_skipped(string $migrationFile, string $restoreStep, string $table): void
    {
        $this->runMigrationStep(migrationPath: $migrationFile, step: $restoreStep);
        $this->runMigrationStep(migrationPath: $migrationFile, step: $restoreStep);

        $this->assertFalse(Schema::hasTable($table));
    }

    private function createWideTable(string $table, string $column, array $values): void
    {
        DB::statement("CREATE TABLE `{$table}` (`id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, `{$column}` decimal(30,12) NOT NULL DEFAULT '0.000000000000', KEY `{$table}_{$column}_index` (`{$column}`)) ENGINE=InnoDB");

        foreach ($values as $value) {
            DB::table($table)->insert([$column => $value]);
        }
    }

    private function columnType(string $table, string $column): ?string
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return strtolower(str_replace(' ', '', $definition['type']));
            }
        }

        return null;
    }

    private function storedValues(string $table, string $column): array
    {
        return DB::table($table)->orderBy('id')->pluck($column)->map(fn (mixed $value): string => (string) $value)->all();
    }
}
