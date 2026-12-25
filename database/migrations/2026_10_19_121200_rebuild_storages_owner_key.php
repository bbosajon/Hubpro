<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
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

    private const LEGACY_CAMPAIGN_TYPE = 'Modules\\B2BManager\\app\\Models\\Campaign';

    private const CAMPAIGN_TYPE = 'Modules\\Wholesale\\app\\Models\\Campaign';

    private const UNIQUE_INDEX = 'storages_owner_key_unique';

    private const DROPPED_INDEXES = [
        'storages_data_id_index' => 'data_id',
        'storages_value_index' => 'value',
    ];

    private array $backupChunkNumbers = [];

    public function up(): void
    {
        if (! Schema::hasTable('storages')) {
            return;
        }

        $this->rewriteLegacyCampaignRows('storages', 'data_type', 'data_id', ['key']);

        if (Schema::hasTable('translations')) {
            $this->rewriteLegacyCampaignRows('translations', 'translationable_type', 'translationable_id', ['locale', 'key']);
        }

        $this->purgeOrphans();

        if (! $this->purgeNonNumericDataIds() || ! $this->removeDuplicateOwnerKeys()) {
            Log::warning('storages: owner key rebuild skipped, a data step could not be backed up');

            return;
        }

        $this->rebuildOwnerKey();
    }

    public function down(): void
    {
        if (! Schema::hasTable('storages')) {
            return;
        }

        if ($this->indexExists(self::UNIQUE_INDEX)) {
            DB::statement('ALTER TABLE `storages` DROP INDEX `'.self::UNIQUE_INDEX.'`');
        }

        if ($this->dataIdColumnType() !== 'varchar') {
            DB::statement('ALTER TABLE `storages` MODIFY `data_id` VARCHAR(100) NOT NULL');
        }

        foreach (self::DROPPED_INDEXES as $name => $column) {
            if (! $this->indexExists($name)) {
                DB::statement("ALTER TABLE `storages` ADD INDEX `{$name}` (`{$column}`)");
            }
        }
    }

    private function rewriteLegacyCampaignRows(string $table, string $typeColumn, string $idColumn, array $identityColumns): void
    {
        $sameIdentity = collect($identityColumns)
            ->map(fn (string $column): string => "`target`.`{$column}` <=> `legacy`.`{$column}`")
            ->implode(' AND ');
        $targetColumns = collect([$idColumn, ...$identityColumns])->map(fn (string $column): string => "`{$column}`")->implode(', ');
        $rewritten = 0;
        $deleted = 0;

        $isBackedUp = $this->backUpInChunks(
            rows: DB::table($table)->where($typeColumn, self::LEGACY_CAMPAIGN_TYPE),
            table: $table,
            idColumn: 'id',
            change: function (Collection $chunk) use ($table, $typeColumn, $idColumn, $sameIdentity, $targetColumns, &$rewritten, &$deleted): void {
                $ids = $chunk->pluck('id')->all();
                $idPlaceholders = implode(', ', array_fill(0, count($ids), '?'));

                $rewritten += DB::update(
                    "UPDATE `{$table}` AS `legacy` SET `legacy`.`{$typeColumn}` = ?
                     WHERE `legacy`.`{$typeColumn}` = ? AND `legacy`.`id` IN ({$idPlaceholders}) AND NOT EXISTS (
                        SELECT 1 FROM (SELECT DISTINCT {$targetColumns} FROM `{$table}` WHERE `{$typeColumn}` = ?) AS `target`
                        WHERE `target`.`{$idColumn}` = `legacy`.`{$idColumn}` AND {$sameIdentity}
                    )",
                    [self::CAMPAIGN_TYPE, self::LEGACY_CAMPAIGN_TYPE, ...$ids, self::CAMPAIGN_TYPE]
                );

                $deleted += DB::table($table)->where($typeColumn, self::LEGACY_CAMPAIGN_TYPE)->whereIn('id', $ids)->delete();
            },
        );

        if (! $isBackedUp) {
            Log::warning("{$table}: legacy campaign rows kept, backup failed", ['rewritten' => $rewritten, 'deleted' => $deleted]);

            return;
        }

        Log::info("{$table}: legacy campaign rows rewritten={$rewritten} deleted_as_duplicate={$deleted}");
    }

    private function purgeOrphans(): void
    {
        foreach (DB::table('storages')->distinct()->pluck('data_type') as $type) {
            if (! class_exists($type) || ! is_subclass_of($type, Model::class)) {
                Log::warning("storages: data_type {$type} has no model class, rows kept");

                continue;
            }

            $model = new $type;
            $table = $model->getTable();

            if (! Schema::hasTable($table)) {
                Log::warning("storages: table {$table} for {$type} is missing, rows kept");

                continue;
            }

            $typeOrphans = DB::table('storages')
                ->where('data_type', $type)
                ->whereRaw("`storages`.`data_id` REGEXP '^[0-9]+$'")
                ->whereRaw(
                    "NOT EXISTS (SELECT 1 FROM `{$table}` WHERE `{$table}`.`{$model->getKeyName()}` = CAST(`storages`.`data_id` AS UNSIGNED))"
                );

            if (! $this->deleteInBackedUpChunks(rows: $typeOrphans, idColumn: 'id', step: "{$type} orphans")) {
                return;
            }
        }
    }

    private function purgeNonNumericDataIds(): bool
    {
        if ($this->dataIdColumnType() === 'bigint') {
            return true;
        }

        return $this->deleteInBackedUpChunks(
            rows: DB::table('storages')->whereRaw("`data_id` NOT REGEXP '^[0-9]+$'"),
            idColumn: 'id',
            step: 'non-numeric data_id',
        );
    }

    private function removeDuplicateOwnerKeys(): bool
    {
        if ($this->indexExists(self::UNIQUE_INDEX)) {
            return true;
        }

        $keptOwnerKeys = DB::table('storages')
            ->selectRaw('LEFT(`data_type`, 191) AS `owner_type`, CAST(`data_id` AS UNSIGNED) AS `owner_id`, LEFT(`key`, 64) AS `owner_key`, MIN(`id`) AS `kept_id`')
            ->whereNotNull('key')
            ->groupByRaw('`owner_type`, `owner_id`, `owner_key`')
            ->havingRaw('COUNT(*) > 1');

        $duplicateRows = DB::table('storages as duplicate')
            ->select('duplicate.*')
            ->joinSub($keptOwnerKeys, 'kept', function (JoinClause $join): void {
                $join->on(DB::raw('LEFT(`duplicate`.`data_type`, 191)'), '=', 'kept.owner_type')
                    ->on(DB::raw('CAST(`duplicate`.`data_id` AS UNSIGNED)'), '=', 'kept.owner_id')
                    ->on(DB::raw('LEFT(`duplicate`.`key`, 64)'), '=', 'kept.owner_key')
                    ->on('duplicate.id', '>', 'kept.kept_id');
            });

        return $this->deleteInBackedUpChunks(rows: $duplicateRows, idColumn: 'duplicate.id', step: 'duplicate owner keys');
    }

    private function deleteInBackedUpChunks(Builder $rows, string $idColumn, string $step): bool
    {
        $deleted = 0;

        $isBackedUp = $this->backUpInChunks(
            rows: $rows,
            table: 'storages',
            idColumn: $idColumn,
            change: function (Collection $chunk) use (&$deleted): void {
                $deleted += DB::table('storages')->whereIn('id', $chunk->pluck('id')->all())->delete();
            },
        );

        if (! $isBackedUp) {
            Log::warning("storages: {$step} kept, backup failed", ['deleted' => $deleted]);

            return false;
        }

        Log::info("storages: {$step} deleted={$deleted}");

        return true;
    }

    private function rebuildOwnerKey(): void
    {
        $alterations = [];

        foreach (array_keys(self::DROPPED_INDEXES) as $name) {
            if ($this->indexExists($name)) {
                $alterations[] = "DROP INDEX `{$name}`";
            }
        }

        if ($this->dataIdColumnType() !== 'bigint') {
            $alterations[] = 'MODIFY `data_id` BIGINT UNSIGNED NOT NULL';
        }

        if (! $this->indexExists(self::UNIQUE_INDEX)) {
            $alterations[] = 'ADD UNIQUE `'.self::UNIQUE_INDEX.'` (`data_type`(191), `data_id`, `key`(64))';
        }

        if ($alterations === []) {
            Log::info('storages: owner key already in place, skipped');

            return;
        }

        $this->applyConstraint(
            table: 'storages',
            constraint: self::UNIQUE_INDEX,
            alteration: fn () => DB::statement('ALTER TABLE `storages` '.implode(', ', $alterations)),
        );
    }

    private function dataIdColumnType(): ?string
    {
        $row = DB::selectOne(
            'SELECT data_type AS column_data_type FROM information_schema.columns AS c WHERE c.table_schema = DATABASE() AND c.table_name = ? AND c.column_name = ?',
            ['storages', 'data_id']
        );

        return $row?->column_data_type;
    }

    private function indexExists(string $name): bool
    {
        return collect(Schema::getIndexes('storages'))->contains('name', $name);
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
