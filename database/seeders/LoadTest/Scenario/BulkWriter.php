<?php

namespace Database\Seeders\LoadTest\Scenario;

use Database\Seeders\LoadTest\LoadTestManifest;
use Database\Seeders\LoadTest\SchemaInspector;
use RuntimeException;

class BulkWriter
{
    private array $buffers = [];

    private array $columnKeys = [];

    private array $knownColumns = [];

    private array $nextIds = [];

    private array $chunkSizes = [];

    private array $writtenCounts = [];

    public function __construct(
        private readonly SchemaInspector $schema,
        private readonly LoadTestManifest $manifest,
    ) {}

    public function nextId(string $table): int
    {
        $this->prepare($table);

        return $this->nextIds[$table];
    }

    public function add(string $table, array $row): int
    {
        $this->prepare($table);

        if (! isset($row['id'])) {
            $row = ['id' => $this->nextIds[$table]] + $row;
        }

        $this->nextIds[$table] = max($this->nextIds[$table], (int) $row['id'] + 1);
        $row = array_intersect_key($row, $this->knownColumns[$table]);
        $this->guardColumns(table: $table, row: $row);
        $this->buffers[$table][] = $row;

        if (count($this->buffers[$table]) >= $this->chunkSizes[$table]) {
            $this->flush($table);
        }

        return (int) $row['id'];
    }

    public function flushAll(): void
    {
        foreach (array_keys($this->buffers) as $table) {
            $this->flush($table);
        }
    }

    public function writtenCounts(): array
    {
        return $this->writtenCounts;
    }

    public function rememberBaseline(string $table): void
    {
        if ($this->manifest->baselineId($table) === null) {
            $this->manifest->remember(table: $table, baselineId: $this->schema->maxId($table));
        }
    }

    private function prepare(string $table): void
    {
        if (isset($this->nextIds[$table])) {
            return;
        }

        $this->rememberBaseline($table);
        $this->nextIds[$table] = $this->schema->maxId($table) + 1;
        $this->buffers[$table] = [];
        $this->writtenCounts[$table] ??= 0;
        $this->knownColumns[$table] = array_flip(array_column($this->schema->columns($table), 'name'));
        $columnCount = max(count($this->schema->columns($table)), 1);
        $this->chunkSizes[$table] = max(min(
            intdiv((int) config('load_test.max_placeholders_per_insert'), $columnCount),
            (int) config('load_test.max_rows_per_insert'),
        ), 1);
    }

    private function flush(string $table): void
    {
        if ($this->buffers[$table] === []) {
            return;
        }

        $rows = $this->buffers[$table];
        $this->buffers[$table] = [];
        $this->schema->connection()->table($table)->insert($rows);
        $this->writtenCounts[$table] += count($rows);
    }

    private function guardColumns(string $table, array $row): void
    {
        $keys = array_keys($row);

        if (! isset($this->columnKeys[$table])) {
            $this->columnKeys[$table] = $keys;

            return;
        }

        if ($keys !== $this->columnKeys[$table]) {
            throw new RuntimeException('Rows for '.$table.' must share one column list; got '.implode(',', array_diff($keys, $this->columnKeys[$table])).' / missing '.implode(',', array_diff($this->columnKeys[$table], $keys)));
        }
    }
}
