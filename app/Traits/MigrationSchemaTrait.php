<?php

namespace App\Traits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait MigrationSchemaTrait
{
    private function columnDefinition(string $table, string $column): ?object
    {
        return DB::selectOne(
            'SELECT DATA_TYPE AS data_type, COLUMN_TYPE AS column_type, NUMERIC_PRECISION AS numeric_precision, NUMERIC_SCALE AS numeric_scale,
                    IS_NULLABLE AS is_nullable, COLUMN_DEFAULT AS column_default
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        );
    }

    private function columnDataType(string $table, string $column): ?string
    {
        $definition = $this->columnDefinition(table: $table, column: $column);

        return $definition === null ? null : strtolower((string) $definition->data_type);
    }

    private function isUnsignedBigInteger(string $table, string $column): bool
    {
        $definition = $this->columnDefinition(table: $table, column: $column);

        return $definition !== null
            && strtolower((string) $definition->data_type) === 'bigint'
            && str_contains(strtolower((string) $definition->column_type), 'unsigned');
    }

    private function indexExists(string $table, string $name): bool
    {
        return Schema::hasTable($table) && collect(Schema::getIndexes($table))->contains('name', $name);
    }

    private function tableStatus(string $table): ?object
    {
        return DB::selectOne(
            'SELECT ENGINE AS table_engine, TABLE_COLLATION AS table_collation FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        );
    }
}
