<?php

use App\Traits\MigrationBackupTrait;
use App\Traits\MigrationReplacementTrait;
use App\Traits\MigrationSchemaTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationBackupTrait;
    use MigrationReplacementTrait;
    use MigrationSchemaTrait;

    private const REPLACED_MIGRATIONS = [
        '2026_10_17_135637_change_decimal_columns_to_30_12',
        '2026_10_19_110400_add_product_satellite_indexes',
        '2026_10_19_110500_add_stock_clearance_indexes',
        '2026_10_19_131300_convert_products_category_and_money_columns',
        '2026_10_19_131400_convert_order_customer_id',
        '2026_10_19_131600_convert_remaining_money_columns',
        '2026_10_19_131700_convert_string_typed_foreign_keys',
        '2026_10_31_104314_make_user_balances_not_null',
        '2026_11_04_103951_restore_products_rating_avg_to_decimal_3_2',
    ];

    private const TARGET_PRECISION = 30;

    private const TARGET_SCALE = 12;

    private const DECIMAL_INTEGER_LIMIT = '1000000000000000000';

    private const DECIMAL_SNAPSHOT_FILE = 'app/decimal-columns-before-30-12.json';

    private const NON_MONEY_DECIMAL_COLUMNS = [
        'products' => ['rating_avg'],
        'products_wholesale' => ['discount_percentage'],
    ];

    private const ALL_COLUMNS = '*';

    private const DECIMAL_COLUMNS_SIZED_BY_THEIR_OWN_MIGRATION = [
        'auction_products' => ['admin_commission_paid'],
        'auction_wallets' => [self::ALL_COLUMNS],
        'auction_wallet_transactions' => [self::ALL_COLUMNS],
        'courier_shipments' => ['cod_remitted_amount'],
        'vendor_cash_collections' => [self::ALL_COLUMNS],
    ];

    private const USER_BALANCE_COLUMNS = ['wallet_balance', 'loyalty_point'];

    private const USER_BALANCE_DEFINITION = 'decimal(30,12) NOT NULL DEFAULT 0';

    private const LEGACY_USER_BALANCE_DEFINITIONS = [
        'wallet_balance' => 'decimal(30,12) NULL DEFAULT NULL',
        'loyalty_point' => 'decimal(30,12) NULL DEFAULT 0',
    ];

    private const RATING_TABLE = 'products';

    private const RATING_COLUMN = 'rating_avg';

    private const RATING_TYPE = 'decimal(3,2)';

    private const HIGHEST_RATING = 5;

    private const UNSIGNED_INTEGER_PATTERN = '^[0-9]{1,19}$';

    private const PRODUCT_TABLE = 'products';

    private const PRODUCT_CATEGORY_COLUMNS = ['category_id', 'sub_category_id', 'sub_sub_category_id'];

    private const PRODUCT_MONEY_COLUMNS = ['tax', 'discount'];

    private const PRODUCT_DECIMAL_PATTERN = '^[[:space:]]*-?([0-9]{1,18}(\\.[0-9]*)?|\\.[0-9]+)[[:space:]]*$';

    private const PRODUCT_SLUG_INDEX = 'idx_products_slug';

    private const PRODUCT_SLUG_UNIQUE_INDEX = 'products_slug_unique';

    private const PRODUCT_SHOP_STATUS_INDEX = 'products_shop_id_status_index';

    private const PRODUCT_REDUNDANT_ADDED_BY_INDEX = 'idx_products_added_by';

    private const LEGACY_PRODUCT_CATEGORY_DEFINITION = 'VARCHAR(191) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL';

    private const LEGACY_PRODUCT_MONEY_DEFINITIONS = [
        'tax' => "VARCHAR(255) COLLATE utf8mb4_unicode_ci NULL DEFAULT '0.00'",
        'discount' => "VARCHAR(191) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '0.00'",
    ];

    private const CUSTOMER_ID_COLUMN = 'customer_id';

    private const CUSTOMER_ID_TABLES = ['orders', 'shipping_addresses'];

    private const ORDER_REDUNDANT_CUSTOMER_INDEX = 'idx_orders_customer';

    private const ORDER_COVERING_CUSTOMER_INDEX = 'idx_orders_customer_id_status';

    private const LEGACY_CUSTOMER_ID_DEFINITION = 'VARCHAR(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL';

    private const NUMERIC_TEXT_PATTERN = '^[[:space:]]*[+-]?([0-9]+([.][0-9]*)?|[.][0-9]+)([eE][+-]?[0-9]+)?[[:space:]]*$';

    private const TEXT_TYPES = ['varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext'];

    private const NON_DECIMAL_MONEY_CONVERSIONS = [
        'withdraw_requests' => ['column' => 'amount', 'default' => '0', 'previous' => "VARCHAR(191) NOT NULL DEFAULT '0.00'"],
        'admin_wallet_histories' => ['column' => 'amount', 'default' => '0', 'previous' => "DOUBLE NOT NULL DEFAULT '0'"],
        'sellers' => ['column' => 'wholesale_free_delivery_over_amount', 'default' => '0', 'previous' => "DOUBLE NOT NULL DEFAULT '0'"],
        'currencies' => ['column' => 'exchange_rate', 'default' => '1', 'previous' => 'VARCHAR(191) NOT NULL'],
    ];

    private const WITHDRAW_SELLER_APPROVED_INDEX = 'withdraw_requests_seller_id_approved_index';

    private const STRING_KEY_PATTERN = '^[0-9]{1,20}$';

    private const STRING_KEY_CONVERSIONS = [
        [
            'table' => 'vendor_withdraw_method_infos',
            'column' => 'user_id',
            'converted' => 'BIGINT UNSIGNED NOT NULL',
            'original' => 'CHAR(36) COLLATE utf8mb4_unicode_ci NOT NULL',
            'index' => 'vendor_withdraw_method_infos_user_id_index',
        ],
        [
            'table' => 'digital_product_otp_verifications',
            'column' => 'order_details_id',
            'converted' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
            'original' => 'VARCHAR(255) COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
            'index' => 'digital_product_otp_verifications_order_details_id_index',
        ],
    ];

    private const SIGNED_INT_MAX = 2147483647;

    private const SATELLITE_PRODUCT_ID_COLUMNS = [
        'product_seos' => 'NOT NULL',
        'digital_product_variations' => 'NOT NULL',
    ];

    private const SATELLITE_UNIQUE_INDEXES = [
        'product_seos' => ['product_seos_product_id_unique' => ['product_id']],
        'product_compares' => ['product_compares_user_id_product_id_unique' => ['user_id', 'product_id']],
    ];

    private const SATELLITE_INDEXES = [
        'digital_product_variations' => ['digital_product_variations_product_id_index' => '`product_id`'],
        'digital_product_authors' => ['digital_product_authors_product_id_index' => '`product_id`'],
        'digital_product_publishing_houses' => ['digital_product_publishing_houses_product_id_index' => '`product_id`'],
        'restock_products' => ['restock_products_product_id_variant_index' => '`product_id`, `variant`(191)'],
    ];

    private const STOCK_CLEARANCE_ID_COLUMNS = [
        'stock_clearance_products' => ['product_id', 'setup_id', 'shop_id', 'user_id'],
        'stock_clearance_setups' => ['shop_id', 'user_id'],
    ];

    private const STOCK_CLEARANCE_INDEXES = [
        'stock_clearance_products' => [
            'stock_clearance_products_product_id_is_active_index' => ['product_id', 'is_active'],
            'stock_clearance_products_setup_id_index' => ['setup_id'],
            'stock_clearance_products_shop_id_index' => ['shop_id'],
        ],
        'stock_clearance_setups' => [
            'stock_clearance_setups_shop_id_index' => ['shop_id'],
            'stock_clearance_setups_user_id_index' => ['user_id'],
        ],
    ];

    public function up(): void
    {
        if ($this->hasRunEveryReplacedMigration(replacedMigrations: self::REPLACED_MIGRATIONS)) {
            return;
        }

        $this->fillMissingUserBalances();
        $this->convertDecimalColumnsToTargetPrecision();
        $this->makeUserBalancesNotNull();
        $this->restoreRatingAverageScale();
        $this->widenSatelliteProductIds();
        $this->addSatelliteKeys();
        $this->widenStockClearanceIds();
        $this->convertProductCategoryAndMoneyColumns();
        $this->convertCustomerIds();
        $this->convertNonDecimalMoneyColumns();
        $this->convertStringTypedKeys();
    }

    public function down(): void
    {
        $this->restoreStringTypedKeys();
        $this->restoreNonDecimalMoneyColumns();
        $this->restoreCustomerIds();
        $this->restoreProductCategoryAndMoneyColumns();
        $this->narrowStockClearanceIds();
        $this->dropSatelliteKeys();
        $this->narrowSatelliteProductIds();
        $this->restoreUserBalancesNullability();
        $this->restoreDecimalColumnsFromSnapshot();
    }

    private function fillMissingUserBalances(): void
    {
        foreach (self::USER_BALANCE_COLUMNS as $column) {
            if (Schema::hasColumn('users', $column)) {
                DB::table('users')->whereNull($column)->update([$column => 0]);
            }
        }
    }

    private function convertDecimalColumnsToTargetPrecision(): void
    {
        $columns = $this->decimalColumnsToConvert();

        if ($columns === []) {
            return;
        }

        $columnsByTable = $this->groupByTable(columns: $columns);
        $this->assertEveryDecimalValueFits(columnsByTable: $columnsByTable);
        $this->logValuesRoundedToTargetScale(columnsByTable: $columnsByTable);
        $this->storeDecimalSnapshot(columns: $columns);

        foreach ($columnsByTable as $table => $tableColumns) {
            $this->alterDecimalColumns(table: $table, columns: $tableColumns, typeOf: fn (array $column): string => $this->targetDecimalType(column: $column));
        }
    }

    private function decimalColumnsToConvert(): array
    {
        $rows = DB::select(
            'SELECT columns.TABLE_NAME AS table_name, columns.COLUMN_NAME AS column_name, columns.COLUMN_TYPE AS column_type,
                    columns.IS_NULLABLE AS is_nullable, columns.COLUMN_DEFAULT AS column_default, columns.EXTRA AS extra,
                    columns.GENERATION_EXPRESSION AS generation_expression, columns.COLUMN_COMMENT AS column_comment
             FROM information_schema.COLUMNS AS columns
             INNER JOIN information_schema.TABLES AS tables
                 ON tables.TABLE_SCHEMA = columns.TABLE_SCHEMA AND tables.TABLE_NAME = columns.TABLE_NAME
             WHERE columns.TABLE_SCHEMA = DATABASE()
               AND tables.TABLE_TYPE = ?
               AND columns.DATA_TYPE = ?
               AND NOT (columns.NUMERIC_PRECISION = ? AND columns.NUMERIC_SCALE = ?)
             ORDER BY columns.TABLE_NAME, columns.ORDINAL_POSITION',
            ['BASE TABLE', 'decimal', self::TARGET_PRECISION, self::TARGET_SCALE],
        );

        return array_values(array_filter(
            array_map(fn (object $row): array => (array) $row, $rows),
            fn (array $column): bool => ! $this->isExcludedDecimalColumn(table: $column['table_name'], column: $column['column_name']),
        ));
    }

    private function isExcludedDecimalColumn(string $table, string $column): bool
    {
        $excludedColumns = [
            ...self::NON_MONEY_DECIMAL_COLUMNS[$table] ?? [],
            ...self::DECIMAL_COLUMNS_SIZED_BY_THEIR_OWN_MIGRATION[$table] ?? [],
        ];

        return in_array($column, $excludedColumns, true) || in_array(self::ALL_COLUMNS, $excludedColumns, true);
    }

    private function groupByTable(array $columns): array
    {
        $columnsByTable = [];

        foreach ($columns as $column) {
            $columnsByTable[$column['table_name']][] = $column;
        }

        return $columnsByTable;
    }

    private function assertEveryDecimalValueFits(array $columnsByTable): void
    {
        $overflowingColumns = [];
        $smallestOverflowingValue = '1'.str_repeat('0', self::TARGET_PRECISION - self::TARGET_SCALE);

        foreach ($columnsByTable as $table => $columns) {
            $checks = array_map(
                fn (array $column): string => sprintf('SUM(ABS(`%s`) >= %s) AS `%s`', $column['column_name'], $smallestOverflowingValue, $column['column_name']),
                $columns,
            );
            $counts = (array) DB::selectOne(sprintf('SELECT %s FROM `%s`', implode(', ', $checks), $table));

            foreach ($counts as $columnName => $overflowingRows) {
                if ((int) $overflowingRows > 0) {
                    $overflowingColumns[] = $table.'.'.$columnName.' ('.$overflowingRows.' rows)';
                }
            }
        }

        if ($overflowingColumns !== []) {
            throw new RuntimeException(sprintf('DECIMAL(%d,%d) holds at most %d integer digits. These columns have larger values and nothing was changed: %s', self::TARGET_PRECISION, self::TARGET_SCALE, self::TARGET_PRECISION - self::TARGET_SCALE, implode(', ', $overflowingColumns)));
        }
    }

    private function logValuesRoundedToTargetScale(array $columnsByTable): void
    {
        foreach ($columnsByTable as $table => $columns) {
            $widerScaleColumns = array_filter($columns, fn (array $column): bool => $this->decimalScale(columnType: $column['column_type']) > self::TARGET_SCALE);

            if ($widerScaleColumns === []) {
                continue;
            }

            $checks = array_map(
                fn (array $column): string => sprintf('SUM(`%1$s` <> ROUND(`%1$s`, %2$d)) AS `%1$s`', $column['column_name'], self::TARGET_SCALE),
                $widerScaleColumns,
            );
            $counts = (array) DB::selectOne(sprintf('SELECT %s FROM `%s`', implode(', ', $checks), $table));

            foreach ($counts as $columnName => $roundedRows) {
                if ((int) $roundedRows > 0) {
                    Log::warning("{$table}.{$columnName}: {$roundedRows} values have more than ".self::TARGET_SCALE.' decimal places and are rounded by the DECIMAL('.self::TARGET_PRECISION.','.self::TARGET_SCALE.') conversion');
                }
            }
        }
    }

    private function decimalScale(string $columnType): int
    {
        return preg_match('/decimal\(\d+,(\d+)\)/i', $columnType, $match) === 1 ? (int) $match[1] : 0;
    }

    private function storeDecimalSnapshot(array $columns): void
    {
        $snapshotPath = storage_path(self::DECIMAL_SNAPSHOT_FILE);

        if (File::exists($snapshotPath)) {
            return;
        }

        File::put($snapshotPath, json_encode($columns, JSON_PRETTY_PRINT));
    }

    private function restoreDecimalColumnsFromSnapshot(): void
    {
        $snapshotPath = storage_path(self::DECIMAL_SNAPSHOT_FILE);

        if (! File::exists($snapshotPath)) {
            return;
        }

        $columns = json_decode(File::get($snapshotPath), true) ?? [];

        foreach ($this->groupByTable(columns: $columns) as $table => $tableColumns) {
            $this->alterDecimalColumns(table: $table, columns: $tableColumns, typeOf: fn (array $column): string => $column['column_type'], isRestoring: true);
        }

        File::delete($snapshotPath);
    }

    private function alterDecimalColumns(string $table, array $columns, Closure $typeOf, bool $isRestoring = false): void
    {
        $modifyClauses = array_map(
            fn (array $column): string => ! $isRestoring && $this->isUserBalanceColumn(table: $table, column: $column['column_name'])
                ? sprintf('MODIFY `%s` %s', $column['column_name'], self::USER_BALANCE_DEFINITION)
                : $this->decimalModifyClause(column: $column, type: $typeOf($column)),
            $columns,
        );

        DB::statement(sprintf('ALTER TABLE `%s` %s', $table, implode(', ', $modifyClauses)));
    }

    private function isUserBalanceColumn(string $table, string $column): bool
    {
        return $table === 'users' && in_array($column, self::USER_BALANCE_COLUMNS, true);
    }

    private function targetDecimalType(array $column): string
    {
        $isUnsigned = str_contains(strtolower($column['column_type']), 'unsigned');

        return sprintf('decimal(%d,%d)%s', self::TARGET_PRECISION, self::TARGET_SCALE, $isUnsigned ? ' unsigned' : '');
    }

    private function decimalModifyClause(array $column, string $type): string
    {
        $clause = sprintf('MODIFY `%s` %s', $column['column_name'], $type);
        $extra = strtoupper((string) $column['extra']);

        if (str_contains($extra, 'GENERATED')) {
            $storage = str_contains($extra, 'STORED') ? 'STORED' : 'VIRTUAL';

            return $clause.sprintf(' GENERATED ALWAYS AS (%s) %s', $column['generation_expression'], $storage).$this->commentClause(column: $column);
        }

        $isNullable = $column['is_nullable'] === 'YES';
        $clause .= $isNullable ? ' NULL' : ' NOT NULL';

        $default = $column['column_default'];
        $hasNoDefault = $default === null || strtoupper((string) $default) === 'NULL';

        if ($hasNoDefault && $isNullable) {
            $clause .= ' DEFAULT NULL';
        } elseif (! $hasNoDefault) {
            $clause .= ' DEFAULT '.DB::getPdo()->quote(trim((string) $default, "'"));
        }

        return $clause.$this->commentClause(column: $column);
    }

    private function commentClause(array $column): string
    {
        $comment = (string) $column['column_comment'];

        return $comment === '' ? '' : ' COMMENT '.DB::getPdo()->quote($comment);
    }

    private function makeUserBalancesNotNull(): void
    {
        $pendingClauses = [];

        foreach (self::USER_BALANCE_COLUMNS as $column) {
            $definition = $this->columnDefinition(table: 'users', column: $column);

            if ($definition === null) {
                continue;
            }

            $isTarget = strtolower((string) $definition->column_type) === 'decimal(30,12)'
                && $definition->is_nullable === 'NO'
                && $definition->column_default !== null
                && (float) $definition->column_default === 0.0;

            if (! $isTarget) {
                $pendingClauses[] = "MODIFY `{$column}` ".self::USER_BALANCE_DEFINITION;
            }
        }

        if ($pendingClauses !== []) {
            $this->fillMissingUserBalances();
            DB::statement('ALTER TABLE `users` '.implode(', ', $pendingClauses));
        }
    }

    private function restoreUserBalancesNullability(): void
    {
        $clauses = [];

        foreach (self::LEGACY_USER_BALANCE_DEFINITIONS as $column => $definition) {
            if (Schema::hasColumn('users', $column)) {
                $clauses[] = "MODIFY `{$column}` {$definition}";
            }
        }

        if ($clauses !== []) {
            DB::statement('ALTER TABLE `users` '.implode(', ', $clauses));
        }
    }

    private function restoreRatingAverageScale(): void
    {
        $definition = $this->columnDefinition(table: self::RATING_TABLE, column: self::RATING_COLUMN);

        if ($definition === null || strtolower(str_replace(' ', '', (string) $definition->column_type)) === self::RATING_TYPE) {
            return;
        }

        $storedRating = sprintf('LEAST(GREATEST(TRUNCATE(`%s`, 2), 0), %d)', self::RATING_COLUMN, self::HIGHEST_RATING);
        DB::update('UPDATE `'.self::RATING_TABLE.'` SET `'.self::RATING_COLUMN.'` = '.$storedRating.' WHERE `'.self::RATING_COLUMN.'` <> '.$storedRating);
        DB::statement('ALTER TABLE `'.self::RATING_TABLE.'` MODIFY `'.self::RATING_COLUMN.'` DECIMAL(3,2) NOT NULL DEFAULT 0');
    }

    private function widenSatelliteProductIds(): void
    {
        foreach (self::SATELLITE_PRODUCT_ID_COLUMNS as $table => $nullability) {
            if (! Schema::hasColumn($table, 'product_id') || $this->isUnsignedBigInteger(table: $table, column: 'product_id')) {
                continue;
            }

            $hasNonNumericValue = DB::table($table)
                ->whereNotNull('product_id')
                ->whereRaw('CAST(product_id AS CHAR) NOT REGEXP ?', ['^[0-9]+$'])
                ->exists();

            if ($hasNonNumericValue) {
                continue;
            }

            DB::statement("ALTER TABLE `{$table}` MODIFY `product_id` BIGINT UNSIGNED {$nullability}");
        }
    }

    private function narrowSatelliteProductIds(): void
    {
        foreach (self::SATELLITE_PRODUCT_ID_COLUMNS as $table => $nullability) {
            if (! Schema::hasColumn($table, 'product_id') || ! $this->isUnsignedBigInteger(table: $table, column: 'product_id')) {
                continue;
            }

            if (DB::table($table)->where('product_id', '>', self::SIGNED_INT_MAX)->exists()) {
                Log::warning("Skipped narrowing {$table}.product_id: values exceed the INT range");

                continue;
            }

            DB::statement("ALTER TABLE `{$table}` MODIFY `product_id` INT(11) {$nullability}");
        }
    }

    private function addSatelliteKeys(): void
    {
        foreach (self::SATELLITE_UNIQUE_INDEXES as $table => $indexes) {
            foreach ($indexes as $index => $columns) {
                $this->addUniqueWhenNoDuplicates(table: $table, index: $index, columns: $columns);
            }
        }

        foreach (self::SATELLITE_INDEXES as $table => $indexes) {
            foreach ($indexes as $index => $columns) {
                if (Schema::hasTable($table) && ! Schema::hasIndex($table, $index)) {
                    DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$index}` ({$columns})");
                }
            }
        }
    }

    private function dropSatelliteKeys(): void
    {
        foreach ([...array_reverse(self::SATELLITE_INDEXES), ...array_reverse(self::SATELLITE_UNIQUE_INDEXES)] as $table => $indexes) {
            foreach (array_keys($indexes) as $index) {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $index)) {
                    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`");
                }
            }
        }
    }

    private function addUniqueWhenNoDuplicates(string $table, string $index, array $columns): void
    {
        if (! Schema::hasTable($table) || Schema::hasIndex($table, $columns, 'unique')) {
            return;
        }

        $duplicateGroups = DB::query()
            ->fromSub(DB::table($table)->select($columns)->groupBy($columns)->havingRaw('COUNT(*) > 1'), 'duplicate_groups')
            ->count();

        if ($duplicateGroups > 0) {
            Log::warning("Skipped UNIQUE {$index} on {$table}(".implode(', ', $columns).'): '.$duplicateGroups.' duplicate group(s) present');

            return;
        }

        DB::statement("ALTER TABLE `{$table}` ADD UNIQUE `{$index}` (`".implode('`, `', $columns).'`)');
    }

    private function widenStockClearanceIds(): void
    {
        foreach (self::STOCK_CLEARANCE_ID_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->convertStockClearanceColumn(table: $table, column: $column, isWidening: true);
            }
        }

        foreach (self::STOCK_CLEARANCE_INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $index => $columns) {
                if (! $this->indexExists(table: $table, name: $index) && Schema::hasColumns($table, $columns)) {
                    DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$index}` (`".implode('`, `', $columns).'`)');
                }
            }
        }
    }

    private function narrowStockClearanceIds(): void
    {
        foreach (self::STOCK_CLEARANCE_INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $index) {
                if ($this->indexExists(table: $table, name: $index)) {
                    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`");
                }
            }
        }

        foreach (self::STOCK_CLEARANCE_ID_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->convertStockClearanceColumn(table: $table, column: $column, isWidening: false);
            }
        }
    }

    private function convertStockClearanceColumn(string $table, string $column, bool $isWidening): void
    {
        if (! Schema::hasColumn($table, $column)) {
            return;
        }

        if ($this->isUnsignedBigInteger(table: $table, column: $column) === $isWidening) {
            return;
        }

        if (! $isWidening && DB::table($table)->where($column, '>', self::SIGNED_INT_MAX)->exists()) {
            Log::warning("Skipped narrowing {$table}.{$column}: values exceed the INT range");

            return;
        }

        if ($isWidening && DB::table($table)->whereNotNull($column)->whereRaw("CAST(`{$column}` AS CHAR) NOT REGEXP '^[0-9]+$'")->exists()) {
            Log::warning("Skipped converting {$table}.{$column}: negative or non-numeric values present");

            return;
        }

        $sqlType = $isWidening ? 'BIGINT UNSIGNED' : 'INT(11)';

        DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` {$sqlType} NULL DEFAULT NULL");
    }

    private function convertProductCategoryAndMoneyColumns(): void
    {
        if (! Schema::hasTable(self::PRODUCT_TABLE)) {
            return;
        }

        $alterations = [
            ...$this->productCategoryColumnAlterations(),
            ...$this->productMoneyColumnAlterations(),
            ...$this->productIndexAlterations(),
        ];

        $uniqueSlugAlterations = $this->productUniqueSlugAlterations();

        if ($alterations === [] && $uniqueSlugAlterations === []) {
            return;
        }

        if ($this->applyProductAlterations(alterations: [...$alterations, ...$uniqueSlugAlterations]) || $uniqueSlugAlterations === [] || $alterations === []) {
            return;
        }

        Log::warning('products: retrying the rebuild without the unique slug');

        $this->applyProductAlterations(alterations: $alterations);
    }

    private function restoreProductCategoryAndMoneyColumns(): void
    {
        if (! Schema::hasTable(self::PRODUCT_TABLE)) {
            return;
        }

        $alterations = [];

        foreach (self::PRODUCT_CATEGORY_COLUMNS as $column) {
            if ($this->columnDataType(table: self::PRODUCT_TABLE, column: $column) === 'bigint') {
                $alterations[] = "MODIFY `{$column}` ".self::LEGACY_PRODUCT_CATEGORY_DEFINITION;
            }
        }

        foreach (self::LEGACY_PRODUCT_MONEY_DEFINITIONS as $column => $definition) {
            if ($this->columnDataType(table: self::PRODUCT_TABLE, column: $column) === 'decimal') {
                $alterations[] = "MODIFY `{$column}` {$definition}";
            }
        }

        if ($this->indexExists(table: self::PRODUCT_TABLE, name: self::PRODUCT_SLUG_UNIQUE_INDEX)) {
            $alterations[] = 'DROP INDEX `'.self::PRODUCT_SLUG_UNIQUE_INDEX.'`';
        }

        if (! $this->indexExists(table: self::PRODUCT_TABLE, name: self::PRODUCT_SLUG_INDEX)) {
            $alterations[] = 'ADD INDEX `'.self::PRODUCT_SLUG_INDEX.'` (`slug`)';
        }

        if ($this->indexExists(table: self::PRODUCT_TABLE, name: self::PRODUCT_SHOP_STATUS_INDEX)) {
            $alterations[] = 'DROP INDEX `'.self::PRODUCT_SHOP_STATUS_INDEX.'`';
        }

        if (! $this->indexExists(table: self::PRODUCT_TABLE, name: self::PRODUCT_REDUNDANT_ADDED_BY_INDEX)) {
            $alterations[] = 'ADD INDEX `'.self::PRODUCT_REDUNDANT_ADDED_BY_INDEX.'` (`added_by`)';
        }

        if ($alterations !== []) {
            DB::statement('ALTER TABLE `'.self::PRODUCT_TABLE.'` '.implode(', ', $alterations));
        }
    }

    private function productCategoryColumnAlterations(): array
    {
        $pendingColumns = array_values(array_filter(
            self::PRODUCT_CATEGORY_COLUMNS,
            fn (string $column): bool => Schema::hasColumn(self::PRODUCT_TABLE, $column) && ! $this->isUnsignedBigInteger(table: self::PRODUCT_TABLE, column: $column),
        ));

        if ($pendingColumns === []) {
            return [];
        }

        $unconvertible = $this->countProductRowsNotMatching(columns: $pendingColumns, pattern: self::UNSIGNED_INTEGER_PATTERN, ignoredValues: ['', '0']);

        if ($unconvertible > 0) {
            Log::warning("products: category id conversion skipped, {$unconvertible} rows hold a non-numeric category id");

            return [];
        }

        $assignments = collect($pendingColumns)->map(fn (string $column): string => "`{$column}` = NULLIF(NULLIF(`{$column}`, ''), '0')")->implode(', ');
        $isNormalized = $this->normalizeProductRows(
            rows: DB::table(self::PRODUCT_TABLE)->where(function (Builder $query) use ($pendingColumns): void {
                foreach ($pendingColumns as $column) {
                    $query->orWhereIn($column, ['', '0']);
                }
            }),
            assignments: $assignments,
        );

        if (! $isNormalized) {
            Log::warning('products: category id conversion skipped, the empty-id normalisation could not be backed up');

            return [];
        }

        return array_map(fn (string $column): string => "MODIFY `{$column}` BIGINT UNSIGNED NULL DEFAULT NULL", $pendingColumns);
    }

    private function productMoneyColumnAlterations(): array
    {
        $pendingColumns = array_values(array_filter(
            self::PRODUCT_MONEY_COLUMNS,
            fn (string $column): bool => Schema::hasColumn(self::PRODUCT_TABLE, $column) && $this->columnDataType(table: self::PRODUCT_TABLE, column: $column) !== 'decimal',
        ));

        if ($pendingColumns === []) {
            return [];
        }

        $unconvertible = $this->countProductRowsNotMatching(columns: $pendingColumns, pattern: self::PRODUCT_DECIMAL_PATTERN, ignoredValues: ['']);

        if ($unconvertible > 0) {
            Log::warning("products: tax and discount conversion skipped, {$unconvertible} rows hold a non-numeric amount");

            return [];
        }

        $assignments = collect($pendingColumns)->map(fn (string $column): string => "`{$column}` = COALESCE(NULLIF(TRIM(`{$column}`), ''), '0')")->implode(', ');
        $isNormalized = $this->normalizeProductRows(
            rows: DB::table(self::PRODUCT_TABLE)->where(function (Builder $query) use ($pendingColumns): void {
                foreach ($pendingColumns as $column) {
                    $query->orWhereNull($column)->orWhereRaw("TRIM(`{$column}`) = ''");
                }
            }),
            assignments: $assignments,
        );

        if (! $isNormalized) {
            Log::warning('products: tax and discount conversion skipped, the empty-amount normalisation could not be backed up');

            return [];
        }

        return array_map(fn (string $column): string => "MODIFY `{$column}` DECIMAL(30,12) NOT NULL DEFAULT 0", $pendingColumns);
    }

    private function productIndexAlterations(): array
    {
        $alterations = [];
        $indexes = collect(Schema::getIndexes(self::PRODUCT_TABLE));

        if (! $indexes->contains('name', self::PRODUCT_SHOP_STATUS_INDEX) && ! $indexes->contains(fn (array $index): bool => $index['columns'] === ['shop_id', 'status'])) {
            $alterations[] = 'ADD INDEX `'.self::PRODUCT_SHOP_STATUS_INDEX.'` (`shop_id`, `status`)';
        }

        $hasWiderAddedByIndex = $indexes->contains(
            fn (array $index): bool => $index['name'] !== self::PRODUCT_REDUNDANT_ADDED_BY_INDEX && $index['type'] !== 'fulltext' && count($index['columns']) > 1 && $index['columns'][0] === 'added_by',
        );

        if ($indexes->contains('name', self::PRODUCT_REDUNDANT_ADDED_BY_INDEX) && $hasWiderAddedByIndex) {
            $alterations[] = 'DROP INDEX `'.self::PRODUCT_REDUNDANT_ADDED_BY_INDEX.'`';
        }

        return $alterations;
    }

    private function productUniqueSlugAlterations(): array
    {
        $hasUniqueSlug = collect(Schema::getIndexes(self::PRODUCT_TABLE))->contains(fn (array $index): bool => $index['unique'] && $index['columns'] === ['slug']);

        if (! Schema::hasColumn(self::PRODUCT_TABLE, 'slug') || $hasUniqueSlug) {
            return [];
        }

        $duplicateGroups = DB::table(self::PRODUCT_TABLE)
            ->whereNotNull('slug')
            ->groupBy('slug')
            ->havingRaw('COUNT(*) > 1')
            ->select('slug')
            ->get()
            ->count();

        if ($duplicateGroups > 0) {
            Log::warning("products: unique slug skipped, {$duplicateGroups} slugs are shared by more than one product");

            return [];
        }

        $alterations = ['ADD UNIQUE `'.self::PRODUCT_SLUG_UNIQUE_INDEX.'` (`slug`)'];

        if ($this->indexExists(table: self::PRODUCT_TABLE, name: self::PRODUCT_SLUG_INDEX)) {
            $alterations[] = 'DROP INDEX `'.self::PRODUCT_SLUG_INDEX.'`';
        }

        return $alterations;
    }

    private function normalizeProductRows(Builder $rows, string $assignments): bool
    {
        return $this->backUpInChunks(
            rows: $rows,
            table: self::PRODUCT_TABLE,
            change: function (Collection $chunk) use ($assignments): void {
                $changed = DB::update(
                    'UPDATE `'.self::PRODUCT_TABLE."` SET {$assignments} WHERE `id` IN (".implode(', ', array_fill(0, $chunk->count(), '?')).')',
                    $chunk->pluck('id')->all(),
                );

                Log::info('products: normalised rows', ['backed_up' => $chunk->count(), 'changed' => $changed]);
            },
        );
    }

    private function countProductRowsNotMatching(array $columns, string $pattern, array $ignoredValues): int
    {
        return DB::table(self::PRODUCT_TABLE)
            ->where(function (Builder $query) use ($columns, $pattern, $ignoredValues): void {
                foreach ($columns as $column) {
                    $query->orWhere(function (Builder $columnQuery) use ($column, $pattern, $ignoredValues): void {
                        $columnQuery->whereNotNull($column)
                            ->whereRaw("TRIM(`{$column}`) NOT IN (".implode(', ', array_fill(0, count($ignoredValues), '?')).')', $ignoredValues)
                            ->whereRaw("`{$column}` NOT REGEXP ?", [$pattern]);
                    });
                }
            })
            ->count();
    }

    private function applyProductAlterations(array $alterations): bool
    {
        try {
            DB::statement('ALTER TABLE `'.self::PRODUCT_TABLE.'` '.implode(', ', $alterations));
            DB::statement('ANALYZE TABLE `'.self::PRODUCT_TABLE.'`');
        } catch (QueryException $exception) {
            Log::warning("products: rebuild skipped: {$exception->getMessage()}");

            return false;
        }

        Log::info('products: rebuilt', ['alterations' => $alterations]);

        return true;
    }

    private function convertCustomerIds(): void
    {
        foreach (self::CUSTOMER_ID_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, self::CUSTOMER_ID_COLUMN)) {
                Log::warning("{$table}: ".self::CUSTOMER_ID_COLUMN.' missing, conversion skipped');

                continue;
            }

            $alterations = $this->customerIdAlterations(table: $table);

            if ($table === 'orders' && $this->indexExists(table: $table, name: self::ORDER_REDUNDANT_CUSTOMER_INDEX) && $this->indexExists(table: $table, name: self::ORDER_COVERING_CUSTOMER_INDEX)) {
                $alterations[] = 'DROP INDEX `'.self::ORDER_REDUNDANT_CUSTOMER_INDEX.'`';
            }

            if ($alterations === []) {
                continue;
            }

            $this->applyAnalyzedAlteration(table: $table, alterations: $alterations);
        }
    }

    private function restoreCustomerIds(): void
    {
        foreach (self::CUSTOMER_ID_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, self::CUSTOMER_ID_COLUMN)) {
                continue;
            }

            $alterations = [];

            if ($this->columnDataType(table: $table, column: self::CUSTOMER_ID_COLUMN) !== 'varchar') {
                $alterations[] = 'MODIFY `'.self::CUSTOMER_ID_COLUMN.'` '.self::LEGACY_CUSTOMER_ID_DEFINITION;
            }

            if ($table === 'orders' && ! $this->indexExists(table: $table, name: self::ORDER_REDUNDANT_CUSTOMER_INDEX)) {
                $alterations[] = 'ADD INDEX `'.self::ORDER_REDUNDANT_CUSTOMER_INDEX.'` (`'.self::CUSTOMER_ID_COLUMN.'`)';
            }

            if ($alterations !== []) {
                DB::statement("ALTER TABLE `{$table}` ".implode(', ', $alterations));
            }
        }
    }

    private function customerIdAlterations(string $table): array
    {
        $definition = $this->columnDefinition(table: $table, column: self::CUSTOMER_ID_COLUMN);
        $isConverted = $definition !== null
            && strtolower((string) $definition->data_type) === 'bigint'
            && str_contains(strtolower((string) $definition->column_type), 'unsigned')
            && $definition->is_nullable === 'YES';

        if ($isConverted) {
            return [];
        }

        $nulled = 0;
        $isBackedUp = $this->backUpInChunks(
            rows: DB::table($table)->where(self::CUSTOMER_ID_COLUMN, ''),
            table: $table,
            change: function (Collection $chunk) use ($table, &$nulled): void {
                $nulled += DB::table($table)->whereIn('id', $chunk->pluck('id')->all())->where(self::CUSTOMER_ID_COLUMN, '')->update([self::CUSTOMER_ID_COLUMN => null]);
            },
        );

        if (! $isBackedUp) {
            Log::warning("{$table}: empty ".self::CUSTOMER_ID_COLUMN.' rows could not be backed up, conversion skipped');

            return [];
        }

        if ($nulled > 0) {
            Log::info("{$table}: {$nulled} empty ".self::CUSTOMER_ID_COLUMN.' values set to null');
        }

        $nonNumericCount = DB::table($table)
            ->whereNotNull(self::CUSTOMER_ID_COLUMN)
            ->whereRaw('`'.self::CUSTOMER_ID_COLUMN.'` NOT REGEXP ?', [self::UNSIGNED_INTEGER_PATTERN])
            ->count();

        if ($nonNumericCount > 0) {
            Log::warning("{$table}: {$nonNumericCount} non-numeric ".self::CUSTOMER_ID_COLUMN.' rows, conversion skipped');

            return [];
        }

        return ['MODIFY `'.self::CUSTOMER_ID_COLUMN.'` BIGINT UNSIGNED NULL DEFAULT NULL'];
    }

    private function convertNonDecimalMoneyColumns(): void
    {
        foreach (self::NON_DECIMAL_MONEY_CONVERSIONS as $table => $conversion) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $conversion['column'])) {
                Log::warning("{$table}.{$conversion['column']}: column missing, money conversion skipped");

                continue;
            }

            $alterations = [];

            if (! $this->isTargetMoneyColumn(table: $table, column: $conversion['column'], default: $conversion['default'])
                && $this->prepareValuesForDecimal(table: $table, column: $conversion['column'], replacement: $conversion['default'])) {
                $alterations[] = "MODIFY `{$conversion['column']}` DECIMAL(".self::TARGET_PRECISION.', '.self::TARGET_SCALE.") NOT NULL DEFAULT '{$conversion['default']}'";
            }

            if ($table === 'withdraw_requests' && $this->canAddWithdrawSellerApprovedIndex()) {
                $alterations[] = 'ADD INDEX `'.self::WITHDRAW_SELLER_APPROVED_INDEX.'` (`seller_id`, `approved`)';
            }

            if ($alterations === []) {
                continue;
            }

            $this->applyAnalyzedAlteration(table: $table, alterations: $alterations);
        }
    }

    private function restoreNonDecimalMoneyColumns(): void
    {
        foreach (self::NON_DECIMAL_MONEY_CONVERSIONS as $table => $conversion) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $conversion['column'])) {
                continue;
            }

            $alterations = [];

            if ($table === 'withdraw_requests' && $this->indexExists(table: $table, name: self::WITHDRAW_SELLER_APPROVED_INDEX)) {
                $alterations[] = 'DROP INDEX `'.self::WITHDRAW_SELLER_APPROVED_INDEX.'`';
            }

            if ($this->columnDataType(table: $table, column: $conversion['column']) === 'decimal') {
                $alterations[] = "MODIFY `{$conversion['column']}` {$conversion['previous']}";
            }

            if ($alterations !== []) {
                DB::statement("ALTER TABLE `{$table}` ".implode(', ', $alterations));
            }
        }
    }

    private function isTargetMoneyColumn(string $table, string $column, string $default): bool
    {
        $definition = $this->columnDefinition(table: $table, column: $column);

        return $definition !== null
            && strtolower((string) $definition->data_type) === 'decimal'
            && (int) $definition->numeric_precision === self::TARGET_PRECISION
            && (int) $definition->numeric_scale === self::TARGET_SCALE
            && $definition->is_nullable === 'NO'
            && $definition->column_default !== null
            && (float) $definition->column_default === (float) $default;
    }

    private function prepareValuesForDecimal(string $table, string $column, string $replacement): bool
    {
        $isTextColumn = in_array($this->columnDataType(table: $table, column: $column), self::TEXT_TYPES, true);

        if (! $isTextColumn) {
            $outOfRange = DB::table($table)->whereRaw("ABS(`{$column}`) >= ?", [self::DECIMAL_INTEGER_LIMIT])->count();

            if ($outOfRange > 0) {
                Log::warning("{$table}.{$column}: {$outOfRange} values exceed DECIMAL(30,12), decimal conversion skipped");

                return false;
            }

            return true;
        }

        $updated = 0;
        $isBackedUp = $this->backUpInChunks(
            rows: DB::table($table)->where(function (Builder $query) use ($column): void {
                $query->whereNull($column)
                    ->orWhereRaw("`{$column}` NOT REGEXP ?", [self::NUMERIC_TEXT_PATTERN])
                    ->orWhereRaw("ABS(CAST(`{$column}` AS DECIMAL(65, 12))) >= ?", [self::DECIMAL_INTEGER_LIMIT]);
            }),
            table: $table,
            change: function (Collection $chunk) use ($table, $column, $replacement, &$updated): void {
                $updated += DB::table($table)->whereIn('id', $chunk->pluck('id')->all())->update([$column => $replacement]);
            },
        );

        if (! $isBackedUp) {
            Log::warning("{$table}.{$column}: non-numeric values kept and decimal conversion skipped, backup failed", ['updated' => $updated]);

            return false;
        }

        if ($updated > 0) {
            Log::info("{$table}.{$column}: {$updated} non-numeric values set to {$replacement}");
        }

        return true;
    }

    private function canAddWithdrawSellerApprovedIndex(): bool
    {
        return Schema::hasColumn('withdraw_requests', 'seller_id')
            && Schema::hasColumn('withdraw_requests', 'approved')
            && ! $this->indexExists(table: 'withdraw_requests', name: self::WITHDRAW_SELLER_APPROVED_INDEX);
    }

    private function convertStringTypedKeys(): void
    {
        foreach (self::STRING_KEY_CONVERSIONS as $conversion) {
            $table = $conversion['table'];
            $column = $conversion['column'];

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                Log::warning("{$table}.{$column}: missing, conversion skipped");

                continue;
            }

            $alterations = [];

            if (! $this->isUnsignedBigInteger(table: $table, column: $column)) {
                $nonConvertibleRows = DB::table($table)->whereNotNull($column)->whereRaw("`{$column}` NOT REGEXP ?", [self::STRING_KEY_PATTERN]);

                if ($nonConvertibleRows->exists()) {
                    $nonConvertibleRows->chunkById(count: self::BACKUP_CHUNK, callback: fn (Collection $chunk): bool => $this->backUpRows(table: $table, rows: $chunk));
                    Log::warning("{$table}.{$column}: non-numeric values found, conversion and index skipped");

                    continue;
                }

                $alterations[] = "MODIFY `{$column}` {$conversion['converted']}";
            }

            if (! Schema::hasIndex($table, $conversion['index'])) {
                $alterations[] = "ADD INDEX `{$conversion['index']}` (`{$column}`)";
            }

            if ($alterations !== []) {
                $this->applyAlteration(table: $table, alterations: $alterations);
            }
        }
    }

    private function restoreStringTypedKeys(): void
    {
        foreach (array_reverse(self::STRING_KEY_CONVERSIONS) as $conversion) {
            $table = $conversion['table'];
            $column = $conversion['column'];

            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $alterations = [];

            if (Schema::hasIndex($table, $conversion['index'])) {
                $alterations[] = "DROP INDEX `{$conversion['index']}`";
            }

            if ($this->isUnsignedBigInteger(table: $table, column: $column)) {
                $alterations[] = "MODIFY `{$column}` {$conversion['original']}";
            }

            if ($alterations !== []) {
                $this->applyAlteration(table: $table, alterations: $alterations);
            }
        }
    }

    private function applyAlteration(string $table, array $alterations): void
    {
        try {
            DB::statement("ALTER TABLE `{$table}` ".implode(', ', $alterations));
        } catch (QueryException $exception) {
            Log::warning("{$table}: alteration skipped: {$exception->getMessage()}");
        }
    }

    private function applyAnalyzedAlteration(string $table, array $alterations): void
    {
        try {
            DB::statement("ALTER TABLE `{$table}` ".implode(', ', $alterations));
            DB::statement("ANALYZE TABLE `{$table}`");
        } catch (QueryException $exception) {
            Log::warning("{$table}: alteration skipped: {$exception->getMessage()}");
        }
    }
};
