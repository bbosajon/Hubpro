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

    private const PARENT_TABLE = 'products';

    private const KEY_COLUMN = 'product_id';

    private const PARENT_KEY_TYPE = 'bigint unsigned';

    private const PRODUCT_TYPE = 'App\\Models\\Product';

    private const PRODUCT_SEO_TYPE = 'App\\Models\\ProductSeo';

    private const SATELLITE_TABLES = ['products_retail', 'product_stocks', 'reviews', 'product_seos'];

    private const CONVERTED_COLUMNS = [
        'product_stocks' => ['now' => 'BIGINT UNSIGNED NULL', 'before' => 'BIGINT NULL', 'was_nullable' => true],
        'reviews' => ['now' => 'BIGINT UNSIGNED NULL', 'before' => 'BIGINT NOT NULL', 'was_nullable' => false],
    ];

    private const NON_PRODUCT_OWNER_COLUMNS = ['reviews' => 'delivery_man_id'];

    private const NULL_KEY_FALLBACK = 0;

    private array $backupChunkNumbers = [];

    public function up(): void
    {
        if (! Schema::hasTable(self::PARENT_TABLE)) {
            return;
        }

        foreach (self::SATELLITE_TABLES as $table) {
            $this->constrainSatellite(table: $table);
        }

        $this->purgeOrphanProductTranslations();
        $this->purgeOrphanProductSeoStorages();
    }

    public function down(): void
    {
        foreach (self::SATELLITE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if ($this->foreignKeyExists(table: $table)) {
                DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$this->foreignKeyName($table)}`");
            }

            $conversion = self::CONVERTED_COLUMNS[$table] ?? null;

            if ($conversion !== null && $this->keyColumnType(table: $table) === self::PARENT_KEY_TYPE) {
                if (! $conversion['was_nullable']) {
                    DB::table($table)->whereNull(self::KEY_COLUMN)->update([self::KEY_COLUMN => self::NULL_KEY_FALLBACK]);
                }

                DB::statement("ALTER TABLE `{$table}` MODIFY `".self::KEY_COLUMN."` {$conversion['before']}");
            }
        }
    }

    private function constrainSatellite(string $table): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, self::KEY_COLUMN)) {
            Log::warning("{$table}: table or ".self::KEY_COLUMN.' missing, foreign key skipped');

            return;
        }

        $hasForeignKey = $this->foreignKeyExists(table: $table);

        if (! $hasForeignKey && (! $this->isInnoDb(table: $table) || ! $this->isInnoDb(table: self::PARENT_TABLE))) {
            Log::warning("{$table}: not InnoDB, foreign key skipped");

            return;
        }

        if (! $hasForeignKey && ! $this->purgeOrphanSatelliteRows(table: $table)) {
            Log::warning("{$table}: foreign key skipped, orphan rows could not be backed up");

            return;
        }

        if (! $this->convertKeyColumn(table: $table)) {
            return;
        }

        if (! $this->detachNonProductRows(table: $table)) {
            Log::warning("{$table}: foreign key skipped, rows owned by another parent could not be backed up");

            return;
        }

        if ($hasForeignKey) {
            return;
        }

        $this->applyConstraint(
            table: $table,
            constraint: $this->foreignKeyName($table),
            alteration: fn () => DB::statement(
                "ALTER TABLE `{$table}` ADD CONSTRAINT `{$this->foreignKeyName($table)}` FOREIGN KEY (`".self::KEY_COLUMN.'`) REFERENCES `'.self::PARENT_TABLE.'` (`id`) ON DELETE CASCADE'
            ),
        );
    }

    private function purgeOrphanSatelliteRows(string $table): bool
    {
        $rows = DB::table($table)
            ->select("{$table}.*")
            ->whereNotNull("{$table}.".self::KEY_COLUMN)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                ->from(self::PARENT_TABLE)
                ->whereColumn(self::PARENT_TABLE.'.id', "{$table}.".self::KEY_COLUMN));

        $ownerColumn = $this->nonProductOwnerColumn(table: $table);

        if ($ownerColumn !== null) {
            $rows->whereNull("{$table}.{$ownerColumn}");
        }

        return $this->deleteInBackedUpChunks(rows: $rows, table: $table, step: 'orphan rows');
    }

    private function detachNonProductRows(string $table): bool
    {
        $ownerColumn = $this->nonProductOwnerColumn(table: $table);

        if ($ownerColumn === null) {
            return true;
        }

        $rows = DB::table($table)
            ->select("{$table}.*")
            ->whereNotNull("{$table}.{$ownerColumn}")
            ->whereNotNull("{$table}.".self::KEY_COLUMN)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                ->from(self::PARENT_TABLE)
                ->whereColumn(self::PARENT_TABLE.'.id', "{$table}.".self::KEY_COLUMN));

        return $this->changeInBackedUpChunks(
            rows: $rows,
            table: $table,
            step: 'rows owned by '.$ownerColumn.' detached from products',
            change: fn (Collection $chunk): int => DB::table($table)->whereIn('id', $chunk->pluck('id')->all())->update([self::KEY_COLUMN => null]),
        );
    }

    private function nonProductOwnerColumn(string $table): ?string
    {
        $ownerColumn = self::NON_PRODUCT_OWNER_COLUMNS[$table] ?? null;

        return $ownerColumn !== null && Schema::hasColumn($table, $ownerColumn) ? $ownerColumn : null;
    }

    private function convertKeyColumn(string $table): bool
    {
        $conversion = self::CONVERTED_COLUMNS[$table] ?? null;

        if ($this->keyColumnType(table: $table) === self::PARENT_KEY_TYPE && ($conversion === null || $this->isKeyColumnNullable(table: $table))) {
            return true;
        }

        if ($conversion === null) {
            Log::warning("{$table}: ".self::KEY_COLUMN.' is '.$this->keyColumnType(table: $table).', not '.self::PARENT_KEY_TYPE.', foreign key skipped');

            return false;
        }

        return $this->applyConstraint(
            table: $table,
            constraint: self::KEY_COLUMN.' '.$conversion['now'],
            alteration: fn () => DB::statement("ALTER TABLE `{$table}` MODIFY `".self::KEY_COLUMN."` {$conversion['now']}"),
        );
    }

    private function purgeOrphanProductTranslations(): void
    {
        if (! Schema::hasTable('translations')) {
            return;
        }

        $rows = DB::table('translations')
            ->select('translations.*')
            ->where('translations.translationable_type', self::PRODUCT_TYPE)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                ->from(self::PARENT_TABLE)
                ->whereColumn(self::PARENT_TABLE.'.id', 'translations.translationable_id'));

        $this->deleteInBackedUpChunks(rows: $rows, table: 'translations', step: 'orphan product translations');
    }

    private function purgeOrphanProductSeoStorages(): void
    {
        if (! Schema::hasTable('storages') || ! Schema::hasTable('product_seos')) {
            return;
        }

        $rows = DB::table('storages')
            ->select('storages.*')
            ->where('storages.data_type', self::PRODUCT_SEO_TYPE)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                ->from('product_seos')
                ->whereColumn('product_seos.id', 'storages.data_id'));

        $this->deleteInBackedUpChunks(rows: $rows, table: 'storages', step: 'orphan product SEO storages');
    }

    private function deleteInBackedUpChunks(Builder $rows, string $table, string $step): bool
    {
        return $this->changeInBackedUpChunks(
            rows: $rows,
            table: $table,
            step: $step,
            change: fn (Collection $chunk): int => DB::table($table)->whereIn('id', $chunk->pluck('id')->all())->delete(),
        );
    }

    private function changeInBackedUpChunks(Builder $rows, string $table, string $step, Closure $change): bool
    {
        $changed = 0;

        $isBackedUp = $this->backUpInChunks(
            rows: $rows,
            table: $table,
            idColumn: "{$table}.id",
            change: function (Collection $chunk) use ($change, &$changed): void {
                $changed += $change($chunk);
            },
        );

        if (! $isBackedUp) {
            Log::warning("{$table}: {$step} kept, backup failed", ['changed' => $changed]);

            return false;
        }

        if ($changed > 0) {
            Log::info("{$table}: {$step} changed={$changed}");
        }

        return true;
    }

    private function foreignKeyName(string $table): string
    {
        return "{$table}_".self::KEY_COLUMN.'_foreign';
    }

    private function foreignKeyExists(string $table): bool
    {
        return DB::selectOne(
            'SELECT kcu.constraint_name AS foreign_key_name FROM information_schema.key_column_usage AS kcu
             WHERE kcu.table_schema = DATABASE() AND kcu.table_name = ? AND kcu.column_name = ? AND kcu.referenced_table_name = ?',
            [$table, self::KEY_COLUMN, self::PARENT_TABLE]
        ) !== null;
    }

    private function keyColumnType(string $table): ?string
    {
        $row = DB::selectOne(
            'SELECT c.column_type AS key_column_type FROM information_schema.columns AS c WHERE c.table_schema = DATABASE() AND c.table_name = ? AND c.column_name = ?',
            [$table, self::KEY_COLUMN]
        );

        return $row === null ? null : preg_replace('/\(\d+\)/', '', strtolower($row->key_column_type));
    }

    private function isKeyColumnNullable(string $table): bool
    {
        $row = DB::selectOne(
            'SELECT c.is_nullable AS key_column_nullable FROM information_schema.columns AS c WHERE c.table_schema = DATABASE() AND c.table_name = ? AND c.column_name = ?',
            [$table, self::KEY_COLUMN]
        );

        return strtoupper((string) $row?->key_column_nullable) === 'YES';
    }

    private function isInnoDb(string $table): bool
    {
        $row = DB::selectOne(
            'SELECT t.engine AS table_engine FROM information_schema.tables AS t WHERE t.table_schema = DATABASE() AND t.table_name = ?',
            [$table]
        );

        return strtolower((string) $row?->table_engine) === 'innodb';
    }

    private function backUpInChunks(Builder $rows, string $table, string $idColumn, Closure $change): bool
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
            column: $idColumn,
            alias: 'id',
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
};
