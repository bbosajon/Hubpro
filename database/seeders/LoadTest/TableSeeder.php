<?php

namespace Database\Seeders\LoadTest;

use Closure;

class TableSeeder
{
    public const REASON_NO_AUTO_INCREMENT_ID = 'no_auto_increment_id';

    public const REASON_MISSING_PARENT_ROWS = 'missing_parent_rows';

    public const REASON_INSERTS_STALLED = 'inserts_stalled';

    public const REASON_PARENTS_EXHAUSTED = 'parents_exhausted';

    private const PURGE_CHUNK = 10000;

    public function __construct(
        private readonly SchemaInspector $schema,
        private readonly LoadTestManifest $manifest,
        private readonly ColumnValueGenerator $generator,
    ) {}

    public function generatedCount(string $table): int
    {
        $baselineId = $this->manifest->baselineId($table);

        return $baselineId === null ? 0 : $this->schema->countAboveId($table, $baselineId);
    }

    public function blockingReason(string $table): ?array
    {
        if (! $this->schema->hasAutoIncrementId($table)) {
            return ['reason' => self::REASON_NO_AUTO_INCREMENT_ID, 'detail' => null];
        }

        foreach ($this->requiredParents($table) as $column => $parentTable) {
            if ($parentTable !== $table && $this->schema->sampleIds($parentTable, 1) === []) {
                return ['reason' => self::REASON_MISSING_PARENT_ROWS, 'detail' => $column.' → '.$parentTable];
            }
        }

        return null;
    }

    public function topUpTo(string $table, int $target, Closure $onProgress): array
    {
        $blocking = $this->blockingReason($table);

        if ($blocking !== null) {
            return ['created' => 0, ...$blocking];
        }

        if ($this->manifest->baselineId($table) === null) {
            $this->manifest->remember(table: $table, baselineId: $this->schema->maxId($table));
        }

        $remaining = $target - $this->generatedCount($table);
        $columns = $this->schema->insertableColumns($table);
        $parentPools = $this->parentPools($table);
        $oneToOneParents = $this->oneToOneParents($table, $columns);
        $parentCursors = array_fill_keys(array_keys($oneToOneParents), 0);
        $chunkSize = $this->chunkSize(count($columns));
        $created = 0;

        while ($remaining > 0) {
            $count = min($chunkSize, $remaining);
            $assignedParentIds = $this->unusedParentIds(table: $table, oneToOneParents: $oneToOneParents, limit: $count, cursors: $parentCursors);

            if ($assignedParentIds !== [] && min(array_map('count', $assignedParentIds)) === 0) {
                return ['created' => $created, 'reason' => self::REASON_PARENTS_EXHAUSTED, 'detail' => implode(', ', array_keys($assignedParentIds))];
            }

            $rowCount = $assignedParentIds === [] ? $count : min(array_map('count', $assignedParentIds));

            foreach ($assignedParentIds as $column => $ids) {
                $parentCursors[$column] = $ids[$rowCount - 1];
            }

            $rows = $this->buildRows(
                table: $table,
                columns: $columns,
                parentPools: $parentPools,
                count: $rowCount,
                assignedParentIds: $assignedParentIds,
            );

            $inserted = $this->schema->connection()->table($table)->insertOrIgnore($rows);

            if ($inserted === 0) {
                return ['created' => $created, 'reason' => self::REASON_INSERTS_STALLED, 'detail' => null];
            }

            $created += $inserted;
            $remaining -= $inserted;
            $onProgress($inserted);
        }

        return ['created' => $created, 'reason' => null, 'detail' => null];
    }

    public function purge(string $table): int
    {
        $baselineId = $this->manifest->baselineId($table);

        if ($baselineId === null) {
            return 0;
        }

        $removed = 0;

        do {
            $deleted = $this->schema->connection()
                ->table($table)
                ->where('id', '>', $baselineId)
                ->orderBy('id')
                ->limit(self::PURGE_CHUNK)
                ->delete();

            $removed += $deleted;
        } while ($deleted > 0);

        $this->manifest->forget($table);

        return $removed;
    }

    private function oneToOneParents(string $table, array $columns): array
    {
        $parents = $this->schema->parentTables($table);
        $oneToOne = [];

        foreach ($columns as $column) {
            if ($column['is_sole_unique'] && isset($parents[$column['name']]) && $parents[$column['name']]['table'] !== $table) {
                $oneToOne[$column['name']] = $parents[$column['name']]['table'];
            }
        }

        return $oneToOne;
    }

    private function unusedParentIds(string $table, array $oneToOneParents, int $limit, array $cursors): array
    {
        $assigned = [];

        foreach ($oneToOneParents as $column => $parentTable) {
            $assigned[$column] = $this->schema->unusedParentIds(table: $table, column: $column, parentTable: $parentTable, limit: $limit, afterId: $cursors[$column] ?? 0);
        }

        return $assigned;
    }

    private function buildRows(string $table, array $columns, array $parentPools, int $count, array $assignedParentIds): array
    {
        $firstSequence = $this->schema->maxId($table) + 1;
        $fixedValues = config('load_test.column_values')[$table] ?? [];
        $rows = [];

        for ($offset = 0; $offset < $count; $offset++) {
            $row = [];

            foreach ($columns as $column) {
                if (isset($fixedValues[$column['name']])) {
                    $row[$column['name']] = $fixedValues[$column['name']][array_rand($fixedValues[$column['name']])];

                    continue;
                }

                if (isset($assignedParentIds[$column['name']])) {
                    $row[$column['name']] = $assignedParentIds[$column['name']][$offset];

                    continue;
                }

                $row[$column['name']] = $this->generator->generate(
                    column: $column,
                    sequence: $firstSequence + $offset,
                    parentIds: $parentPools[$column['name']] ?? [],
                );
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function parentPools(string $table): array
    {
        $poolSize = (int) config('load_test.parent_id_pool_size');
        $ceiling = (int) config('load_test.fallback_parent_id_ceiling');
        $pools = [];

        foreach ($this->schema->parentTables($table) as $column => $parent) {
            $ids = $this->schema->sampleIds($parent['table'], $poolSize);

            $pools[$column] = match (true) {
                $ids !== [] => $ids,
                $this->isNullable($table, $column) => [null],
                $parent['is_declared'] => [],
                default => range(1, $ceiling),
            };
        }

        return $pools;
    }

    private function requiredParents(string $table): array
    {
        $required = [];

        foreach ($this->schema->parentTables($table) as $column => $parent) {
            if ($parent['is_declared'] && ! $this->isNullable($table, $column)) {
                $required[$column] = $parent['table'];
            }
        }

        return $required;
    }

    private function isNullable(string $table, string $column): bool
    {
        foreach ($this->schema->columns($table) as $definition) {
            if ($definition['name'] === $column) {
                return $definition['is_nullable'];
            }
        }

        return false;
    }

    private function chunkSize(int $columnCount): int
    {
        $byPlaceholders = intdiv((int) config('load_test.max_placeholders_per_insert'), max($columnCount, 1));

        return max(min($byPlaceholders, (int) config('load_test.max_rows_per_insert')), 1);
    }
}
