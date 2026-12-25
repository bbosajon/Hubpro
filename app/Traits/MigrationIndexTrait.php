<?php

namespace App\Traits;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

trait MigrationIndexTrait
{
    private function findIndex(string $table, string $name): ?array
    {
        return collect(Schema::getIndexes($table))->first(fn (array $index): bool => $index['name'] === $name);
    }

    private function isLeftPrefixCovered(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index): bool => array_slice($index['columns'], 0, count($columns)) === $columns);
    }

    private function hasUniqueOn(string $table, array $columns): bool
    {
        $wanted = array_map('strtolower', $columns);

        return collect(Schema::getIndexes($table))->contains(
            fn (array $index): bool => $index['unique'] && array_map('strtolower', $index['columns']) === $wanted,
        );
    }

    private function columnList(array $columns): string
    {
        return implode(', ', array_map(fn (string $column): string => '`'.$column.'`', $columns));
    }

    private function replaceIndex(string $table, string $name, array $columns): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
            return;
        }

        $current = $this->findIndex(table: $table, name: $name);

        if ($current !== null && $current['columns'] === $columns) {
            return;
        }

        $dropClause = $current === null ? '' : "DROP INDEX `{$name}`, ";
        DB::statement("ALTER TABLE `{$table}` {$dropClause}ADD INDEX `{$name}` ({$this->columnList(columns: $columns)})");
    }

    private function addIndexUnlessNamed(string $table, string $name, array $columns): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns) || Schema::hasIndex($table, $name)) {
            return;
        }

        DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$name}` ({$this->columnList(columns: $columns)})");
    }

    private function dropIndexIfCovered(string $table, string $index, array $excluded = []): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $target = $this->findIndex(table: $table, name: $index);

        if ($target === null || $target['primary'] || $target['unique']) {
            return;
        }

        $covering = collect(Schema::getIndexes($table))
            ->reject(fn (array $candidate): bool => $candidate['name'] === $index || in_array($candidate['name'], $excluded, true))
            ->reject(fn (array $candidate): bool => in_array(strtolower((string) $candidate['type']), ['fulltext', 'spatial'], true))
            ->first(fn (array $candidate): bool => array_slice($candidate['columns'], 0, count($target['columns'])) === $target['columns']);

        if ($covering === null || ! $this->backsEveryForeignKey(table: $table, target: $target, covering: $covering)) {
            Log::warning("{$table}.{$index}: kept, no safe covering index");

            return;
        }

        $this->applyConstraint(table: $table, constraint: $index, alteration: fn () => DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$index}`"));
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

    private function applyConstraint(string $table, string $constraint, Closure $alteration): bool
    {
        try {
            $alteration();
        } catch (QueryException $exception) {
            Log::warning("Constraint {$constraint} on {$table} skipped: {$exception->getMessage()}");

            return false;
        }

        return true;
    }
}
