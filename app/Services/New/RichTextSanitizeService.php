<?php

namespace App\Services\New;

use App\Utils\RichText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final class RichTextSanitizeService
{
    private const CHUNK_SIZE = 200;

    private const BACKUP_SUFFIX = '_richtext_backup';

    private const MAX_IDENTIFIER_LENGTH = 64;

    private const STORED_DESCRIPTION_TARGETS = [
        ['table' => 'products', 'column' => 'details', 'where' => []],
        ['table' => 'translations', 'column' => 'value', 'where' => ['key' => 'description', 'translationable_type' => 'App\\Models\\Product']],
        ['table' => 'translations', 'column' => 'value', 'where' => ['key' => 'details', 'translationable_type' => 'App\\Models\\Product']],
        ['table' => 'auction_products', 'column' => 'details', 'where' => []],
        ['table' => 'translations', 'column' => 'value', 'where' => ['key' => 'description', 'translationable_type' => 'Modules\\Auction\\app\\Models\\AuctionProduct']],
        ['table' => 'translations', 'column' => 'value', 'where' => ['key' => 'details', 'translationable_type' => 'Modules\\Auction\\app\\Models\\AuctionProduct']],
        ['table' => 'blogs', 'column' => 'description', 'where' => []],
        ['table' => 'blog_translations', 'column' => 'value', 'where' => ['key' => 'description', 'translation_type' => 'Modules\\Blog\\app\\Models\\Blog']],
    ];

    public function getStoredDescriptionTargets(): array
    {
        return array_values(array_filter(
            self::STORED_DESCRIPTION_TARGETS,
            fn (array $target): bool => Schema::hasTable($target['table']),
        ));
    }

    public function run(string $table, string $column, string $key = 'id', bool $write = false, array $where = []): array
    {
        $this->assertTargetExists(table: $table, column: $column, key: $key, whereColumns: array_keys($where));

        $backupTable = $this->backupTableName(table: $table, column: $column);

        if ($write) {
            $this->ensureBackupTable(backupTable: $backupTable);
        }

        $scanned = 0;
        $changed = 0;

        DB::table($table)
            ->whereNotNull($column)
            ->where($where)
            ->chunkById(self::CHUNK_SIZE, function ($rows) use ($table, $column, $key, $write, $backupTable, &$scanned, &$changed): void {
                $scanned += $rows->count();
                $updates = [];

                foreach ($rows as $row) {
                    $original = (string) $row->{$column};
                    $clean = RichText::clean($original);

                    if ($clean !== $original) {
                        $updates[$row->{$key}] = ['original' => $original, 'clean' => $clean];
                    }
                }

                $changed += count($updates);

                if ($write && $updates !== []) {
                    $this->writeChunk(table: $table, column: $column, key: $key, backupTable: $backupTable, updates: $updates);
                }
            }, $key);

        return ['scanned' => $scanned, 'changed' => $changed, 'backup_table' => $write ? $backupTable : null];
    }

    public function backupTableName(string $table, string $column): string
    {
        return $table.'_'.$column.self::BACKUP_SUFFIX;
    }

    private function writeChunk(string $table, string $column, string $key, string $backupTable, array $updates): void
    {
        DB::transaction(function () use ($table, $column, $key, $backupTable, $updates): void {
            DB::table($backupTable)->insert(array_map(
                fn ($rowKey, $pair) => ['row_key' => (string) $rowKey, 'original_value' => $pair['original'], 'created_at' => now()],
                array_keys($updates),
                $updates,
            ));

            foreach ($updates as $rowKey => $pair) {
                DB::table($table)->where($key, $rowKey)->update([$column => $pair['clean']]);
            }
        });
    }

    private function ensureBackupTable(string $backupTable): void
    {
        if (Schema::hasTable($backupTable)) {
            return;
        }

        Schema::create($backupTable, function ($blueprint): void {
            $blueprint->id();
            $blueprint->string('row_key', 191)->index();
            $blueprint->longText('original_value')->nullable();
            $blueprint->timestamp('created_at')->nullable();
        });
    }

    private function assertTargetExists(string $table, string $column, string $key, array $whereColumns): void
    {
        if (! Schema::hasTable($table)) {
            throw new InvalidArgumentException("Table {$table} does not exist.");
        }

        foreach ($whereColumns as $whereColumn) {
            if (trim((string) $whereColumn) === '') {
                throw new InvalidArgumentException('The where option needs a column name before the equals sign.');
            }
        }

        foreach ([$column, $key, ...$whereColumns] as $name) {
            if (! Schema::hasColumn($table, $name)) {
                throw new InvalidArgumentException("Column {$table}.{$name} does not exist.");
            }
        }

        if (! $this->isUniqueKey(table: $table, key: $key)) {
            throw new InvalidArgumentException("Column {$table}.{$key} is not the primary key or a unique index.");
        }

        if (strlen($this->backupTableName(table: $table, column: $column)) > self::MAX_IDENTIFIER_LENGTH) {
            throw new InvalidArgumentException('The backup table name would be too long.');
        }
    }

    private function isUniqueKey(string $table, string $key): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['primary'] || $index['unique']) && $index['columns'] === [$key]) {
                return true;
            }
        }

        return false;
    }
}
