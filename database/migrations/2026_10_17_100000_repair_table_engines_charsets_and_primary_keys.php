<?php

use App\Traits\MigrationReplacementTrait;
use App\Traits\MigrationSchemaTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationReplacementTrait;
    use MigrationSchemaTrait;

    private const REPLACED_MIGRATIONS = [
        '2026_10_19_120800_add_translation_jobs_indexes_and_engine_fixes',
        '2026_10_31_120100_raise_orders_auto_increment_to_first_order_id',
        '2026_10_31_120100_restore_missing_primary_key_auto_increment',
    ];

    private const ENGINE_CONVERSIONS = ['subscriptions' => ['to' => 'InnoDB', 'from' => 'MyISAM']];

    private const CHARSET_CONVERSIONS = [
        'colors' => [
            'to' => ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
            'from' => ['charset' => 'utf8', 'collation' => 'utf8_unicode_ci'],
        ],
    ];

    private const INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];

    private const FIRST_ORDER_ID = 100001;

    public function up(): void
    {
        if ($this->hasRunEveryReplacedMigration(replacedMigrations: self::REPLACED_MIGRATIONS)) {
            return;
        }

        foreach (self::ENGINE_CONVERSIONS as $table => $conversion) {
            $this->convertEngine(table: $table, engine: $conversion['to']);
        }

        foreach (self::CHARSET_CONVERSIONS as $table => $conversion) {
            $this->convertCharset(table: $table, charset: $conversion['to']['charset'], collation: $conversion['to']['collation']);
        }

        $this->restoreMissingPrimaryKeyAutoIncrement();
        $this->raiseOrdersAutoIncrementToFirstOrderId();
    }

    public function down(): void
    {
        foreach (self::ENGINE_CONVERSIONS as $table => $conversion) {
            $this->convertEngine(table: $table, engine: $conversion['from']);
        }

        foreach (self::CHARSET_CONVERSIONS as $table => $conversion) {
            $this->convertCharset(table: $table, charset: $conversion['from']['charset'], collation: $conversion['from']['collation']);
        }
    }

    private function convertEngine(string $table, string $engine): void
    {
        if (! Schema::hasTable($table)) {
            Log::warning("Skipped engine change: table {$table} is missing.");

            return;
        }

        if (strcasecmp((string) $this->tableStatus(table: $table)?->table_engine, $engine) === 0) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` ENGINE={$engine}");
    }

    private function convertCharset(string $table, string $charset, string $collation): void
    {
        if (! Schema::hasTable($table)) {
            Log::warning("Skipped charset change: table {$table} is missing.");

            return;
        }

        if (strcasecmp((string) $this->tableStatus(table: $table)?->table_collation, $collation) === 0) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` CONVERT TO CHARACTER SET {$charset} COLLATE {$collation}");
    }

    private function restoreMissingPrimaryKeyAutoIncrement(): void
    {
        $columns = $this->primaryIdColumnsWithoutAutoIncrement();

        if ($columns === []) {
            return;
        }

        $sqlMode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;

        DB::statement("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'NO_AUTO_VALUE_ON_ZERO')");
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($columns as $column) {
                DB::statement("ALTER TABLE `{$column->table_name}` MODIFY `id` {$column->column_type} NOT NULL AUTO_INCREMENT");
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            DB::statement('SET SESSION sql_mode = ?', [$sqlMode]);
        }
    }

    private function primaryIdColumnsWithoutAutoIncrement(): array
    {
        $singleColumnPrimaryTables = DB::table('information_schema.key_column_usage')
            ->select('table_name')
            ->where('table_schema', DB::getDatabaseName())
            ->where('constraint_name', 'PRIMARY')
            ->groupBy('table_name')
            ->havingRaw('COUNT(*) = 1');

        return DB::table('information_schema.columns as c')
            ->join('information_schema.tables as t', function ($join): void {
                $join->on('t.table_schema', '=', 'c.table_schema')->on('t.table_name', '=', 'c.table_name');
            })
            ->select('c.table_name as table_name', 'c.column_type as column_type')
            ->where('c.table_schema', DB::getDatabaseName())
            ->where('t.table_type', 'BASE TABLE')
            ->where('c.column_name', 'id')
            ->where('c.column_key', 'PRI')
            ->whereIn('c.data_type', self::INTEGER_TYPES)
            ->where('c.extra', 'not like', '%auto_increment%')
            ->whereIn('c.table_name', $singleColumnPrimaryTables)
            ->get()
            ->all();
    }

    private function raiseOrdersAutoIncrementToFirstOrderId(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        $nextOrderId = max(
            self::FIRST_ORDER_ID,
            (int) DB::table('orders')->max('id') + 1,
            Schema::hasTable('order_details') ? (int) DB::table('order_details')->max('order_id') + 1 : 0,
        );

        if ($this->ordersAutoIncrement() >= $nextOrderId) {
            return;
        }

        DB::statement('ALTER TABLE `'.DB::getTablePrefix().'orders` AUTO_INCREMENT = '.$nextOrderId);
    }

    private function ordersAutoIncrement(): int
    {
        if (DB::select("SHOW VARIABLES LIKE 'information_schema_stats_expiry'") !== []) {
            DB::statement('SET SESSION information_schema_stats_expiry = 0');
        }

        return (int) DB::selectOne(
            'SELECT AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [DB::getDatabaseName(), DB::getTablePrefix().'orders'],
        )?->next_id;
    }
};
