<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class BackupLedgerSources extends Command
{
    protected $signature = 'ledger:backup-sources {--list : Show the backups already taken}';

    protected $description = 'Write every table the ledger is built from to dated JSON-lines files under storage/app/db-backups/ledger, so the ledger can always be checked against the data it was converted from';

    private const SOURCE_TABLES = [
        'orders',
        'order_details',
        'order_transactions',
        'order_status_histories',
        'order_taxes',
        'refund_requests',
        'withdraw_requests',
        'loyalty_point_transactions',
        'seller_wallets',
        'deliveryman_wallets',
        'auction_transactions',
        'auction_participants',
        'auction_commission_payments',
        'auction_withdraws',
    ];

    private const BACKUP_ROOT = 'app/db-backups';

    private const LEDGER_DIRECTORY = 'app/db-backups/ledger';

    private const MANIFEST_FILE = 'manifest.json';

    private const JOURNALS_TABLE = 'ledger_journals';

    private const CHUNK_SIZE = 1000;

    private const DENY_ALL_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    public function handle(): int
    {
        if ($this->option('list')) {
            return $this->listBackups();
        }

        $takenAt = Carbon::now();
        $directory = storage_path(self::LEDGER_DIRECTORY.'/'.$takenAt->format('Ymd_His').'-'.Str::random(16));

        try {
            $this->protectBackupDirectory(directory: storage_path(self::BACKUP_ROOT));
            $this->protectBackupDirectory(directory: storage_path(self::LEDGER_DIRECTORY));
            $this->protectBackupDirectory(directory: $directory);
        } catch (Throwable $exception) {
            $this->error('The backup directory could not be prepared: '.$exception->getMessage());

            return self::FAILURE;
        }

        $manifest = ['taken_at' => $takenAt->toDateTimeString(), 'ledger_journals' => $this->countRows(table: self::JOURNALS_TABLE), 'tables' => []];
        $rows = [];

        foreach (self::SOURCE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $rows[] = [$table, '—', '—', 'skipped: table not found'];

                continue;
            }

            $file = $table.'.jsonl';
            $writtenCount = $this->writeTableToFile(table: $table, path: $directory.'/'.$file);
            $sourceCount = $this->countRows(table: $table);
            $isComplete = $writtenCount !== null && $writtenCount === $sourceCount;
            $manifest['tables'][$table] = ['backup_file' => $file, 'rows' => $writtenCount ?? 0, 'complete' => $isComplete];
            $rows[] = [$table, $file, $writtenCount ?? '—', match (true) {
                $writtenCount === null => 'file could not be written',
                $isComplete => 'ok',
                default => 'row count differs from source ('.$sourceCount.')',
            }];
        }

        $manifestPath = $directory.'/'.self::MANIFEST_FILE;
        File::put($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT));

        $this->table(['Source table', 'Backup file', 'Rows', 'Status'], $rows);
        $this->info('Manifest written to '.$manifestPath);

        return collect($manifest['tables'])->every(fn (array $table): bool => $table['complete']) ? self::SUCCESS : self::FAILURE;
    }

    private function writeTableToFile(string $table, string $path): ?int
    {
        $temporaryPath = $path.'.tmp';
        $writtenCount = 0;

        try {
            $handle = fopen($temporaryPath, 'wb');

            if ($handle === false) {
                throw new RuntimeException("{$temporaryPath} could not be opened");
            }

            try {
                DB::table($table)->chunkById(self::CHUNK_SIZE, function ($chunk) use ($handle, &$writtenCount): void {
                    $lines = $chunk->map(fn (object $row): string => json_encode((array) $row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->implode("\n")."\n";

                    if (fwrite($handle, $lines) !== strlen($lines)) {
                        throw new RuntimeException('chunk was not written in full');
                    }

                    $writtenCount += $chunk->count();
                }, 'id');
            } finally {
                fclose($handle);
            }

            if (! rename($temporaryPath, $path)) {
                throw new RuntimeException("{$temporaryPath} could not be moved into place");
            }

            $fileLineCount = $this->countFileLines(path: $path);
        } catch (Throwable $exception) {
            File::delete($temporaryPath);
            $this->error("{$table}: {$exception->getMessage()}");

            return null;
        }

        return $fileLineCount === $writtenCount ? $writtenCount : null;
    }

    private function countFileLines(string $path): int
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("{$path} could not be opened to verify it");
        }

        $lines = 0;

        while (fgets($handle) !== false) {
            $lines++;
        }

        fclose($handle);

        return $lines;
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

    private function listBackups(): int
    {
        $manifests = File::exists(storage_path(self::LEDGER_DIRECTORY)) ? File::glob(storage_path(self::LEDGER_DIRECTORY.'/*/'.self::MANIFEST_FILE)) : [];

        if ($manifests === []) {
            $this->info('No ledger source backups taken yet.');

            return self::SUCCESS;
        }

        $this->table(['Backup', 'Taken at', 'Tables', 'Rows', 'Ledger journals at the time'], array_map(function (string $path): array {
            $manifest = json_decode(File::get($path), true);

            return [basename(dirname($path)), $manifest['taken_at'], count($manifest['tables']), array_sum(array_column($manifest['tables'], 'rows')), $manifest['ledger_journals'] ?? '—'];
        }, $manifests));

        return self::SUCCESS;
    }

    private function countRows(string $table): int
    {
        return Schema::hasTable($table) ? DB::table($table)->count() : 0;
    }
}
