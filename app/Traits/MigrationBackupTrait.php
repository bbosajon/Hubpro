<?php

namespace App\Traits;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use ReflectionClass;
use RuntimeException;
use Throwable;

trait MigrationBackupTrait
{
    private const BACKUP_CHUNK = 1000;

    private const BACKUP_ROOT = 'app/db-backups/migrations';

    private const DENY_ALL_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    private array $backupChunkNumbers = [];

    private function backUpInChunks(Builder $rows, string $table, Closure $change, string $idColumn = 'id'): bool
    {
        $isBackedUp = true;

        $rows->chunkById(
            count: self::BACKUP_CHUNK,
            callback: function (Collection $chunk) use ($table, $change, &$isBackedUp): bool {
                if (! $this->backUpRows(table: $table, rows: $chunk)) {
                    $isBackedUp = false;

                    return false;
                }

                $change($chunk);

                return true;
            },
            column: $idColumn,
            alias: $idColumn === 'id' ? null : 'id',
        );

        return $isBackedUp;
    }

    private function backUpRows(string $table, Collection $rows): bool
    {
        $directory = storage_path(self::BACKUP_ROOT.'/'.$this->migrationName());
        $chunkNumber = $this->backupChunkNumbers[$table] = ($this->backupChunkNumbers[$table] ?? 0) + 1;
        $path = $directory.'/'.implode('-', [DB::getDatabaseName(), $table, now()->format('YmdHis'), Str::random(16), $chunkNumber]).'.json';
        $temporaryPath = $path.'.tmp';
        $rowIds = $rows->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();

        try {
            $this->protectBackupDirectory(directory: dirname($directory, 2));
            $this->protectBackupDirectory(directory: dirname($directory));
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

    private function migrationName(): string
    {
        return pathinfo((string) (new ReflectionClass($this))->getFileName(), PATHINFO_FILENAME);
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
}
