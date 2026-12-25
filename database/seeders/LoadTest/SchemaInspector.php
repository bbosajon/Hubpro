<?php

namespace Database\Seeders\LoadTest;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SchemaInspector
{
    private const DEFAULT_AVERAGE_ROW_BYTES = 200;

    private array $columns = [];

    private array $parents = [];

    private ?array $tableNames = null;

    private ?bool $hasStatisticsExpiry = null;

    public function __construct(private readonly string $connectionName) {}

    public function connection(): Connection
    {
        return DB::connection($this->connectionName);
    }

    public function databaseName(): string
    {
        return $this->connection()->getDatabaseName();
    }

    public function tableNames(): array
    {
        if ($this->tableNames === null) {
            $this->tableNames = $this->connection()
                ->table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', $this->databaseName())
                ->where('TABLE_TYPE', 'BASE TABLE')
                ->orderBy('TABLE_NAME')
                ->pluck('TABLE_NAME')
                ->all();
        }

        return $this->tableNames;
    }

    public function tableExists(string $table): bool
    {
        return in_array($table, $this->tableNames(), true);
    }

    public function isExcluded(string $table): bool
    {
        return Str::is(config('load_test.excluded_tables'), $table);
    }

    public function hasAutoIncrementId(string $table): bool
    {
        foreach ($this->columns($table) as $column) {
            if ($column['name'] === 'id') {
                return $column['is_auto_increment'];
            }
        }

        return false;
    }

    public function insertableColumns(string $table): array
    {
        return array_values(array_filter(
            $this->columns($table),
            static fn (array $column): bool => ! $column['is_auto_increment'] && ! $column['is_generated'],
        ));
    }

    public function columns(string $table): array
    {
        if (! isset($this->columns[$table])) {
            $uniqueIndexes = $this->uniqueIndexes($table);
            $uniqueColumns = array_merge([], ...$uniqueIndexes);
            $soleUniqueColumns = array_merge([], ...array_filter($uniqueIndexes, static fn (array $columns): bool => count($columns) === 1));

            $this->columns[$table] = $this->connection()
                ->table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', $this->databaseName())
                ->where('TABLE_NAME', $table)
                ->orderBy('ORDINAL_POSITION')
                ->get(['COLUMN_NAME', 'DATA_TYPE', 'COLUMN_TYPE', 'IS_NULLABLE', 'CHARACTER_MAXIMUM_LENGTH', 'NUMERIC_PRECISION', 'NUMERIC_SCALE', 'EXTRA', 'COLUMN_DEFAULT'])
                ->map(static fn (object $row): array => [
                    'name' => $row->COLUMN_NAME,
                    'data_type' => strtolower($row->DATA_TYPE),
                    'column_type' => strtolower($row->COLUMN_TYPE),
                    'is_nullable' => $row->IS_NULLABLE === 'YES',
                    'max_length' => $row->CHARACTER_MAXIMUM_LENGTH === null ? null : (int) $row->CHARACTER_MAXIMUM_LENGTH,
                    'precision' => $row->NUMERIC_PRECISION === null ? null : (int) $row->NUMERIC_PRECISION,
                    'scale' => $row->NUMERIC_SCALE === null ? null : (int) $row->NUMERIC_SCALE,
                    'is_auto_increment' => str_contains(strtolower($row->EXTRA), 'auto_increment'),
                    'is_generated' => str_contains(strtolower($row->EXTRA), 'generated'),
                    'is_unique' => in_array($row->COLUMN_NAME, $uniqueColumns, true),
                    'is_sole_unique' => in_array($row->COLUMN_NAME, $soleUniqueColumns, true),
                    'default' => $row->COLUMN_DEFAULT,
                ])
                ->all();
        }

        return $this->columns[$table];
    }

    public function parentTables(string $table): array
    {
        if (isset($this->parents[$table])) {
            return $this->parents[$table];
        }

        $declared = $this->declaredParentTables($table);
        $parents = [];

        foreach ($this->columns($table) as $column) {
            if (! $this->isIntegerType($column['data_type']) || $column['is_auto_increment']) {
                continue;
            }

            $parent = $declared[$column['name']] ?? $this->conventionalParentTable(table: $table, column: $column['name']);

            if ($parent !== null) {
                $parents[$column['name']] = [
                    'table' => $parent,
                    'is_declared' => isset($declared[$column['name']]),
                ];
            }
        }

        return $this->parents[$table] = $parents;
    }

    public function orderByDependencies(array $tables): array
    {
        $ordered = [];
        $visiting = [];

        $visit = function (string $table) use (&$visit, &$ordered, &$visiting, $tables): void {
            if (isset($ordered[$table]) || isset($visiting[$table])) {
                return;
            }

            $visiting[$table] = true;

            foreach ($this->parentTables($table) as $parent) {
                if ($parent['table'] !== $table && in_array($parent['table'], $tables, true)) {
                    $visit($parent['table']);
                }
            }

            unset($visiting[$table]);
            $ordered[$table] = true;
        };

        foreach ($tables as $table) {
            $visit($table);
        }

        return array_keys($ordered);
    }

    public function maxId(string $table): int
    {
        return (int) $this->connection()->table($table)->max('id');
    }

    public function countAboveId(string $table, int $id): int
    {
        return $this->connection()->table($table)->where('id', '>', $id)->count();
    }

    public function sampleIds(string $table, int $limit): array
    {
        return $this->connection()
            ->table($table)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function averageRowBytes(string $table): int
    {
        $this->useFreshTableStatistics();

        $average = $this->connection()
            ->table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $this->databaseName())
            ->where('TABLE_NAME', $table)
            ->value('AVG_ROW_LENGTH');

        return (int) $average > 0 ? (int) $average : self::DEFAULT_AVERAGE_ROW_BYTES;
    }

    public function largestTables(int $limit): array
    {
        $this->useFreshTableStatistics();

        return $this->connection()
            ->table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $this->databaseName())
            ->where('TABLE_TYPE', 'BASE TABLE')
            ->orderByDesc('TABLE_ROWS')
            ->limit($limit)
            ->pluck('TABLE_ROWS', 'TABLE_NAME')
            ->map(static fn (mixed $rows): int => (int) $rows)
            ->all();
    }

    public function explain(string $sql, array $bindings): array
    {
        if (! str_starts_with(strtolower(ltrim($sql)), 'select')) {
            return [];
        }

        return array_map(
            static fn (object $row): array => (array) $row,
            $this->connection()->select('EXPLAIN '.$sql, $bindings),
        );
    }

    public function isIntegerType(string $dataType): bool
    {
        return in_array($dataType, ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'], true);
    }

    public function unusedParentIds(string $table, string $column, string $parentTable, int $limit, int $afterId = 0): array
    {
        return $this->connection()
            ->table($parentTable.' as parent')
            ->leftJoin($table.' as child', 'child.'.$column, '=', 'parent.id')
            ->where('parent.id', '>', $afterId)
            ->whereNull('child.'.$column)
            ->orderBy('parent.id')
            ->limit($limit)
            ->pluck('parent.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function useFreshTableStatistics(): void
    {
        $this->hasStatisticsExpiry ??= $this->connection()->select("SHOW VARIABLES LIKE 'information_schema_stats_expiry'") !== [];

        if ($this->hasStatisticsExpiry) {
            $this->connection()->statement('SET SESSION information_schema_stats_expiry = 0');
        }
    }

    private function uniqueIndexes(string $table): array
    {
        return $this->connection()
            ->table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', $this->databaseName())
            ->where('TABLE_NAME', $table)
            ->where('NON_UNIQUE', 0)
            ->where('INDEX_NAME', '<>', 'PRIMARY')
            ->orderBy('SEQ_IN_INDEX')
            ->get(['INDEX_NAME', 'COLUMN_NAME'])
            ->groupBy('INDEX_NAME')
            ->map(static fn ($rows): array => $rows->pluck('COLUMN_NAME')->all())
            ->values()
            ->all();
    }

    private function declaredParentTables(string $table): array
    {
        return $this->connection()
            ->table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', $this->databaseName())
            ->where('TABLE_NAME', $table)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->pluck('REFERENCED_TABLE_NAME', 'COLUMN_NAME')
            ->all();
    }

    private function conventionalParentTable(string $table, string $column): ?string
    {
        $mapped = config('load_test.parent_tables');

        if (array_key_exists($column, $mapped)) {
            return $mapped[$column] ?? $table;
        }

        if (! str_ends_with($column, '_id')) {
            return null;
        }

        $candidate = Str::plural(Str::beforeLast($column, '_id'));

        return $this->tableExists($candidate) && $this->hasAutoIncrementId($candidate) ? $candidate : null;
    }
}
