<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'ai_chat_sessions' => [
            'ai_chat_sessions_customer_id_index' => ['customer_id'],
            'ai_chat_sessions_guest_id_index' => ['guest_id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $name => $columns) {
                $this->dropIndexIfCovered(table: $table, index: $name, excluded: array_keys($indexes));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $name => $columns) {
                if (! $this->indexExists($table, $name) && Schema::hasColumns($table, $columns)) {
                    $this->addIndex(table: $table, index: $name, columns: $columns);
                }
            }
        }
    }

    private function indexExists(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains('name', $name);
    }

    private function addIndex(string $table, string $index, array $columns): void
    {
        $columnList = collect($columns)->map(fn (string $column): string => "`{$column}`")->implode(', ');

        try {
            DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$index}` ({$columnList})");
        } catch (QueryException $exception) {
            Log::warning("{$table}.{$index}: add skipped: {$exception->getMessage()}");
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
