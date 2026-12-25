<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const BACKUP_CHUNK = 1000;

    private const DENY_ALL_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    private const SIGNED_INT_MAX = 2147483647;

    private const MONEY_PRECISION = 30;

    private const MONEY_SCALE = 12;

    private const MONEY_LIMIT = '1000000000000000000';

    private const ORDER_TAX_MONEY_COLUMNS = ['tax_rate', 'tax_amount', 'before_tax_amount', 'after_tax_amount'];

    private const ORDER_TAX_KEY_COLUMNS = ['order_id', 'taxable_id'];

    private const ORDER_TAX_INDEXES = [
        'order_taxes_order_index' => '(`order_id`, `tax_for`)',
        'order_taxes_taxable_index' => '(`taxable_type`(191), `taxable_id`, `tax_for`)',
        'order_taxes_report_index' => '(`tax_for`, `order_type`, `created_at`)',
    ];

    private const ORDER_TAX_INDEX_COLUMNS = [
        'order_taxes_order_index' => ['order_id', 'tax_for'],
        'order_taxes_taxable_index' => ['taxable_type', 'taxable_id', 'tax_for'],
        'order_taxes_report_index' => ['tax_for', 'order_type', 'created_at'],
    ];

    private const ORDER_TAXES_REDUNDANT_INDEX = 'order_taxes_tax_for_index';

    private const TAXABLES_REDUNDANT_INDEX = 'taxables_owner_index';

    private const TAXABLES_OWNER_COLUMNS = ['taxable_type', 'taxable_id'];

    private const PRIOR_MONEY_DEFINITION = 'DOUBLE(23,8) NOT NULL DEFAULT \'0.00000000\'';

    private const PRIOR_KEY_DEFINITION = 'INT(11) NULL DEFAULT NULL';

    private array $backupChunkNumbers = [];

    public function up(): void
    {
        if (Schema::hasTable('order_taxes')) {
            $this->convertOrderTaxes();
        }

        if (Schema::hasTable('taxes')) {
            $this->convertTaxRate();
        }

        if (Schema::hasTable('taxables')) {
            $this->dropRedundantTaxablesIndex();
        }

        $this->dropIndexIfCovered(table: 'order_taxes', index: self::ORDER_TAXES_REDUNDANT_INDEX);
    }

    public function down(): void
    {
        if (Schema::hasTable('order_taxes') && Schema::hasColumn('order_taxes', 'tax_for')
            && ! $this->indexExists(table: 'order_taxes', name: self::ORDER_TAXES_REDUNDANT_INDEX)) {
            DB::statement('ALTER TABLE `order_taxes` ADD INDEX `'.self::ORDER_TAXES_REDUNDANT_INDEX.'` (`tax_for`)');
        }

        if (Schema::hasTable('order_taxes')) {
            $this->restoreOrderTaxes();
        }

        if (Schema::hasTable('taxes') && $this->isMoneyColumn(table: 'taxes', column: 'tax_rate')) {
            DB::statement('ALTER TABLE `taxes` MODIFY `tax_rate` '.self::PRIOR_MONEY_DEFINITION);
        }

        if (Schema::hasTable('taxables') && ! $this->indexExists(table: 'taxables', name: self::TAXABLES_REDUNDANT_INDEX)
            && Schema::hasColumns('taxables', self::TAXABLES_OWNER_COLUMNS)) {
            DB::statement('ALTER TABLE `taxables` ADD INDEX `'.self::TAXABLES_REDUNDANT_INDEX.'` (`taxable_type`, `taxable_id`)');
        }
    }

    private function convertOrderTaxes(): void
    {
        $alterations = [];

        foreach (self::ORDER_TAX_MONEY_COLUMNS as $column) {
            if (! Schema::hasColumn('order_taxes', $column) || $this->isMoneyColumn(table: 'order_taxes', column: $column)) {
                continue;
            }

            if ($this->hasValuesOutOfMoneyRange(table: 'order_taxes', column: $column)) {
                Log::warning("order_taxes: {$column} holds a value outside DECIMAL(30,12), conversion skipped");

                continue;
            }

            $alterations[] = "MODIFY `{$column}` DECIMAL(30,12) NOT NULL DEFAULT 0";
        }

        foreach (self::ORDER_TAX_KEY_COLUMNS as $column) {
            if (! Schema::hasColumn('order_taxes', $column) || $this->isUnsignedBigInteger(table: 'order_taxes', column: $column)) {
                continue;
            }

            if (! $this->clearInvalidKeys(column: $column)) {
                Log::warning("order_taxes: {$column} conversion skipped, invalid keys could not be backed up");

                continue;
            }

            $alterations[] = "MODIFY `{$column}` BIGINT UNSIGNED NULL DEFAULT NULL";
        }

        foreach (self::ORDER_TAX_INDEXES as $name => $columns) {
            if ($this->indexExists(table: 'order_taxes', name: $name)) {
                continue;
            }

            if (! Schema::hasColumns('order_taxes', self::ORDER_TAX_INDEX_COLUMNS[$name])) {
                Log::warning("order_taxes: {$name} skipped, a column is missing");

                continue;
            }

            $alterations[] = "ADD INDEX `{$name}` {$columns}";
        }

        $this->alterTable(table: 'order_taxes', alterations: $alterations);
    }

    private function convertTaxRate(): void
    {
        if (! Schema::hasColumn('taxes', 'tax_rate') || $this->isMoneyColumn(table: 'taxes', column: 'tax_rate')) {
            return;
        }

        if ($this->hasValuesOutOfMoneyRange(table: 'taxes', column: 'tax_rate')) {
            Log::warning('taxes: tax_rate holds a value outside DECIMAL(30,12), conversion skipped');

            return;
        }

        $this->alterTable(table: 'taxes', alterations: ['MODIFY `tax_rate` DECIMAL(30,12) NOT NULL DEFAULT 0']);
    }

    private function dropRedundantTaxablesIndex(): void
    {
        if (! $this->indexExists(table: 'taxables', name: self::TAXABLES_REDUNDANT_INDEX)) {
            return;
        }

        if (! $this->hasCoveringOwnerIndex()) {
            Log::warning('taxables: '.self::TAXABLES_REDUNDANT_INDEX.' kept, no other index leads with the owner columns');

            return;
        }

        $this->alterTable(table: 'taxables', alterations: ['DROP INDEX `'.self::TAXABLES_REDUNDANT_INDEX.'`']);
    }

    private function restoreOrderTaxes(): void
    {
        $alterations = [];

        foreach (array_keys(self::ORDER_TAX_INDEXES) as $name) {
            if ($this->indexExists(table: 'order_taxes', name: $name)) {
                $alterations[] = "DROP INDEX `{$name}`";
            }
        }

        foreach (self::ORDER_TAX_MONEY_COLUMNS as $column) {
            if (Schema::hasColumn('order_taxes', $column) && $this->isMoneyColumn(table: 'order_taxes', column: $column)) {
                $alterations[] = "MODIFY `{$column}` ".self::PRIOR_MONEY_DEFINITION;
            }
        }

        foreach (self::ORDER_TAX_KEY_COLUMNS as $column) {
            if (! Schema::hasColumn('order_taxes', $column) || ! $this->isUnsignedBigInteger(table: 'order_taxes', column: $column)) {
                continue;
            }

            if (DB::table('order_taxes')->where($column, '>', self::SIGNED_INT_MAX)->exists()) {
                Log::warning("Skipped narrowing order_taxes.{$column}: values exceed the INT range");

                continue;
            }

            $alterations[] = "MODIFY `{$column}` ".self::PRIOR_KEY_DEFINITION;
        }

        if ($alterations !== []) {
            DB::statement('ALTER TABLE `order_taxes` '.implode(', ', $alterations));
        }
    }

    private function clearInvalidKeys(string $column): bool
    {
        $cleared = 0;

        $isBackedUp = $this->backUpInChunks(
            rows: DB::table('order_taxes')->whereNotNull($column)->whereRaw("CAST(`{$column}` AS CHAR) NOT REGEXP '^[0-9]+$'"),
            table: 'order_taxes',
            change: function (Collection $chunk) use ($column, &$cleared): void {
                $cleared += DB::table('order_taxes')->whereIn('id', $chunk->pluck('id')->all())->update([$column => null]);
            },
        );

        if (! $isBackedUp) {
            Log::warning("order_taxes: invalid {$column} values kept, backup failed", ['cleared' => $cleared]);

            return false;
        }

        if ($cleared > 0) {
            Log::info("order_taxes: invalid {$column} values set to null", ['cleared' => $cleared]);
        }

        return true;
    }

    private function hasValuesOutOfMoneyRange(string $table, string $column): bool
    {
        return DB::table($table)->whereRaw("ABS(`{$column}`) >= ?", [self::MONEY_LIMIT])->exists();
    }

    private function isMoneyColumn(string $table, string $column): bool
    {
        $definition = $this->columnDefinition(table: $table, column: $column);

        return $definition !== null
            && $definition->data_type === 'decimal'
            && (int) $definition->numeric_precision === self::MONEY_PRECISION
            && (int) $definition->numeric_scale === self::MONEY_SCALE
            && $definition->is_nullable === 'NO'
            && $definition->column_default !== null
            && (float) $definition->column_default === 0.0;
    }

    private function isUnsignedBigInteger(string $table, string $column): bool
    {
        $definition = $this->columnDefinition(table: $table, column: $column);

        return $definition !== null
            && $definition->data_type === 'bigint'
            && str_contains($definition->column_type, 'unsigned')
            && $definition->is_nullable === 'YES';
    }

    private function columnDefinition(string $table, string $column): ?object
    {
        return DB::selectOne(
            'SELECT c.DATA_TYPE AS data_type, c.COLUMN_TYPE AS column_type, c.NUMERIC_PRECISION AS numeric_precision, c.NUMERIC_SCALE AS numeric_scale, c.IS_NULLABLE AS is_nullable, c.COLUMN_DEFAULT AS column_default FROM information_schema.columns AS c WHERE c.table_schema = DATABASE() AND c.table_name = ? AND c.column_name = ?',
            [$table, $column]
        );
    }

    private function indexExists(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains('name', $name);
    }

    private function hasCoveringOwnerIndex(): bool
    {
        return collect(Schema::getIndexes('taxables'))
            ->reject(fn (array $index): bool => $index['name'] === self::TAXABLES_REDUNDANT_INDEX)
            ->contains(fn (array $index): bool => array_slice($index['columns'], 0, count(self::TAXABLES_OWNER_COLUMNS)) === self::TAXABLES_OWNER_COLUMNS
                && $this->hasFullLengthOwnerColumns(index: $index['name']));
    }

    private function hasFullLengthOwnerColumns(string $index): bool
    {
        return ! DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'taxables')
            ->where('index_name', $index)
            ->whereIn('column_name', self::TAXABLES_OWNER_COLUMNS)
            ->whereNotNull('sub_part')
            ->exists();
    }

    private function alterTable(string $table, array $alterations): void
    {
        if ($alterations === []) {
            Log::info("{$table}: already converted, skipped");

            return;
        }

        try {
            DB::statement("ALTER TABLE `{$table}` ".implode(', ', $alterations));
            DB::statement("ANALYZE TABLE `{$table}`");
        } catch (QueryException $exception) {
            Log::warning("{$table}: conversion skipped: {$exception->getMessage()}");
        }
    }

    private function backUpInChunks(Builder $rows, string $table, Closure $change): bool
    {
        $isBackedUp = true;

        $rows->chunkById(
            count: self::BACKUP_CHUNK,
            callback: function (Collection $chunk) use ($table, $change, &$isBackedUp): bool {
                if (! $this->backupRows(table: $table, rows: $chunk)) {
                    $isBackedUp = false;

                    return false;
                }

                $change($chunk);

                return true;
            },
        );

        return $isBackedUp;
    }

    private function backupRows(string $table, Collection $rows): bool
    {
        $directory = storage_path('app/db-backups/migrations/'.pathinfo(__FILE__, PATHINFO_FILENAME));
        $chunkNumber = $this->backupChunkNumbers[$table] = ($this->backupChunkNumbers[$table] ?? 0) + 1;
        $path = $directory.'/'.implode('-', [DB::getDatabaseName(), $table, now()->format('YmdHis'), Str::random(16), $chunkNumber]).'.json';
        $temporaryPath = $path.'.tmp';
        $rowIds = $rows->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();

        try {
            $this->protectBackupDirectory(directory: dirname($directory, 2));
            $this->protectBackupDirectory(directory: $directory);

            $json = json_encode($rows->map(fn (object $row): array => (array) $row)->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

            if ($json === false) {
                throw new RuntimeException('rows could not be encoded: '.json_last_error_msg());
            }

            if (File::put($temporaryPath, $json) !== strlen($json)) {
                throw new RuntimeException("{$temporaryPath} was not written in full");
            }

            if (! rename($temporaryPath, $path)) {
                throw new RuntimeException("{$temporaryPath} could not be moved into place");
            }

            $writtenIds = collect(json_decode(File::get($path), true))->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
        } catch (Throwable $exception) {
            File::delete($temporaryPath);

            Log::warning("Migration backup of {$table} failed: {$exception->getMessage()}", ['path' => $path]);

            return false;
        }

        if ($writtenIds !== $rowIds) {
            Log::warning("Migration backup of {$table} could not be verified", ['path' => $path]);

            return false;
        }

        Log::info("Migration backup of {$table} written", ['path' => $path, 'rows' => count($rowIds)]);

        return true;
    }

    private function protectBackupDirectory(string $directory): void
    {
        File::ensureDirectoryExists($directory);

        foreach (['.htaccess' => self::DENY_ALL_HTACCESS, 'index.html' => ''] as $file => $contents) {
            if (! File::exists($directory.'/'.$file) && File::put($directory.'/'.$file, $contents) === false) {
                throw new RuntimeException("{$directory}/{$file} could not be written");
            }
        }
    }

    private function dropIndexIfCovered(string $table, string $index, array $excluded = []): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $indexes = collect(Schema::getIndexes($table));
        $target = $indexes->first(fn (array $candidate): bool => $candidate['name'] === $index);

        if ($target === null || $target['primary'] || $target['unique']) {
            return;
        }

        $covering = $indexes
            ->reject(fn (array $candidate): bool => $candidate['name'] === $index || in_array($candidate['name'], $excluded, true))
            ->reject(fn (array $candidate): bool => in_array(strtolower((string) $candidate['type']), ['fulltext', 'spatial'], true))
            ->first(fn (array $candidate): bool => array_slice($candidate['columns'], 0, count($target['columns'])) === $target['columns']);

        if ($covering === null || ! $this->backsEveryForeignKey(table: $table, target: $target, covering: $covering)) {
            Log::warning("{$table}.{$index}: kept, no safe covering index");

            return;
        }

        try {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`");
        } catch (QueryException $exception) {
            Log::warning("{$table}.{$index}: drop skipped: {$exception->getMessage()}");
        }
    }

    private function backsEveryForeignKey(string $table, array $target, array $covering): bool
    {
        $foreignKeys = DB::table('information_schema.key_column_usage')
            ->selectRaw('constraint_name AS foreign_key_name, column_name AS foreign_key_column')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $table)
            ->whereNotNull('referenced_table_name')
            ->orderBy('constraint_name')
            ->orderBy('ordinal_position')
            ->get()
            ->groupBy('foreign_key_name');

        foreach ($foreignKeys as $columns) {
            $foreignKey = $columns->pluck('foreign_key_column')->all();

            if (array_slice($target['columns'], 0, count($foreignKey)) === $foreignKey
                && array_slice($covering['columns'], 0, count($foreignKey)) !== $foreignKey) {
                return false;
            }
        }

        return true;
    }
};
