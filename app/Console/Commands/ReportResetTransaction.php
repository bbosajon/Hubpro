<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ReportResetTransaction extends Command
{
    protected $signature = 'report:reset-transaction
        {--money : Empty every money ledger and set every balance to 0, keeping orders}
        {--all : Everything in --money, plus every order and what hangs off it}
        {--status : Print row counts and balance totals only, changing nothing}
        {--restore= : Load a backup taken by this command, or any .sql or .sql.gz dump}
        {--yes : Skip the confirmation on a local or testing environment; a server always asks}
        {--no-backup : Skip the mysqldump taken before a reset}';

    protected $description = 'Reset transaction data so report QA can start from zero. Customers, vendors, products, stock, settings and carts are kept';

    private const MODE_MONEY = 'money';

    private const MODE_ALL = 'all';

    private const MODE_STATUS = 'status';

    private const MODE_RESTORE = 'restore';

    private const DISPOSABLE_ENVIRONMENTS = ['local', 'testing'];

    private const BACKUP_ROOT = 'app/db-backups';

    private const BACKUP_DIRECTORY = 'app/db-backups/transaction-reset';

    private const DENY_ALL_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    private const MYSQL_BINARY_DIRECTORIES = ['/Applications/MAMP/Library/bin/mysql57/bin', '/Applications/MAMP/Library/bin'];

    private const DUMP_COMPLETED_MARKER = 'Dump completed';

    private const BACKUP_ATTEMPTS = 3;

    private const BACKUP_RETRY_SECONDS = 3;

    private const AUCTION_TAX_FOR = 'tax_for_auctions';

    private const USERS_TABLE = 'users';

    private const ORDER_TAXES_TABLE = 'order_taxes';

    private const MONEY_TABLES = [
        'wallet_transactions',
        'loyalty_point_transactions',
        'order_transactions',
        'order_transaction_daily_summaries',
        'transactions',
        'refund_transactions',
        'delivery_man_transactions',
        'withdraw_requests',
        'payment_requests',
        'admin_wallet_histories',
        'seller_wallet_histories',
        'customer_wallet_histories',
        'auction_transactions',
        'auction_commission_payments',
        'auction_withdraws',
        'ledger_entries',
        'ledger_balances',
        'ledger_reconciliation_issues',
        'ledger_journals',
        'ledger_sequences',
        'ledger_periods',
    ];

    private const ORDER_TABLES = [
        'courier_tracking_events',
        'courier_shipments',
        'courier_webhook_logs',
        'orders',
        'order_daily_summaries',
        'order_details',
        'order_details_rewards',
        'order_taxes',
        'order_status_histories',
        'order_edit_histories',
        'order_expected_delivery_histories',
        'order_delivery_verifications',
        'offline_payments',
        'refund_requests',
        'refund_statuses',
        'delivery_histories',
    ];

    private const BALANCE_COLUMNS = [
        self::USERS_TABLE => ['wallet_balance', 'loyalty_point'],
        'admin_wallets' => ['inhouse_earning', 'withdrawn', 'commission_earned', 'delivery_charge_earned', 'pending_amount', 'total_tax_collected'],
        'seller_wallets' => ['total_earning', 'withdrawn', 'commission_given', 'commission_due', 'pending_withdraw', 'delivery_charge_earned', 'collected_cash', 'total_tax_collected'],
        'deliveryman_wallets' => ['current_balance', 'cash_in_hand', 'pending_withdraw', 'total_withdraw'],
        'customer_wallets' => ['balance', 'royality_points'],
    ];

    private const REFERRAL_USAGE_COLUMNS = ['referral_customers' => ['is_used', 'is_used_by_refer', 'ordered_notify', 'delivered_notify', 'is_checked']];

    private const STATUS_COUNT_TABLES = [
        'orders',
        'order_transactions',
        'transactions',
        'wallet_transactions',
        'loyalty_point_transactions',
        'refund_requests',
        'refund_transactions',
        'withdraw_requests',
        'delivery_man_transactions',
        'auction_transactions',
        'ledger_journals',
        'ledger_entries',
    ];

    private const STATUS_SUM_COLUMNS = [
        ['table' => self::USERS_TABLE, 'column' => 'wallet_balance', 'label' => 'customers wallet_balance sum'],
        ['table' => self::USERS_TABLE, 'column' => 'loyalty_point', 'label' => 'customers loyalty_point sum'],
        ['table' => 'seller_wallets', 'column' => 'total_earning', 'label' => 'seller_wallets total_earning sum'],
        ['table' => 'admin_wallets', 'column' => 'inhouse_earning', 'label' => 'admin_wallets inhouse_earning sum'],
        ['table' => 'admin_wallets', 'column' => 'pending_amount', 'label' => 'admin_wallets pending_amount sum'],
        ['table' => 'deliveryman_wallets', 'column' => 'current_balance', 'label' => 'deliveryman_wallets current_balance sum'],
    ];

    public function handle(): int
    {
        $modes = array_filter([self::MODE_MONEY, self::MODE_ALL, self::MODE_STATUS], fn (string $mode): bool => (bool) $this->option($mode));

        if ($this->option(self::MODE_RESTORE) !== null) {
            $modes[] = self::MODE_RESTORE;
        }

        if (count($modes) !== 1) {
            $this->error('Choose exactly one of --money, --all, --status or --restore=<file>. Run with --help for details.');

            return self::FAILURE;
        }

        $mode = reset($modes);

        if ($mode === self::MODE_STATUS) {
            $this->printStatus();

            return self::SUCCESS;
        }

        if (app()->environment('production')) {
            $this->error('Refusing to run: APP_ENV is production.');

            return self::FAILURE;
        }

        return $mode === self::MODE_RESTORE ? $this->restoreBackup(file: (string) $this->option(self::MODE_RESTORE)) : $this->resetTransactions(mode: $mode);
    }

    private function resetTransactions(string $mode): int
    {
        $this->printStatus();

        $warning = $mode === self::MODE_ALL
            ? 'This DELETES all orders, refunds and every transaction, and sets every wallet and balance to 0.'
            : 'This DELETES every transaction row and sets every wallet and balance to 0. Orders are kept.';

        if (! $this->isConfirmed(warning: $warning) || ! $this->takeBackup()) {
            return self::FAILURE;
        }

        $this->info("Resetting ({$mode}) ...");

        try {
            $this->emptyTransactionData(mode: $mode);
        } catch (Throwable $exception) {
            $this->error('The reset stopped partway: '.$exception->getMessage());
            $this->error('Some tables are already empty. Restore the backup printed above with --restore=<file>.');

            return self::FAILURE;
        }

        $this->clearApplicationCache();
        $this->printStatus();
        $this->info("Reset finished ({$mode}).");

        return self::SUCCESS;
    }

    private function emptyTransactionData(string $mode): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            $this->truncateTables(tables: self::MONEY_TABLES);

            if ($mode === self::MODE_MONEY) {
                $this->deleteAuctionTaxes();
            }

            $this->zeroColumns(tableColumns: self::BALANCE_COLUMNS);

            if ($mode === self::MODE_ALL) {
                $this->truncateTables(tables: self::ORDER_TABLES);
                $this->zeroColumns(tableColumns: self::REFERRAL_USAGE_COLUMNS);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function truncateTables(array $tables): void
    {
        foreach (array_intersect($tables, $this->baseTables()) as $table) {
            $this->tableQuery(table: $table)->truncate();
        }
    }

    private function deleteAuctionTaxes(): void
    {
        if (in_array(self::ORDER_TAXES_TABLE, $this->baseTables(), true)) {
            $this->tableQuery(table: self::ORDER_TAXES_TABLE)->where('tax_for', self::AUCTION_TAX_FOR)->delete();
        }
    }

    private function zeroColumns(array $tableColumns): void
    {
        $baseTables = $this->baseTables();

        foreach ($tableColumns as $table => $columns) {
            $existingColumns = in_array($table, $baseTables, true) ? array_intersect($columns, Schema::getColumnListing($table)) : [];

            if ($existingColumns === []) {
                continue;
            }

            $this->tableQuery(table: $table)
                ->when($table === self::USERS_TABLE, fn (Builder $query): Builder => $query->where('id', '<>', 0))
                ->update(array_fill_keys($existingColumns, 0));
        }
    }

    private function restoreBackup(string $file): int
    {
        if (! File::isFile($file)) {
            $this->error("Backup file not found: {$file}");

            return self::FAILURE;
        }

        if (! $this->isConfirmed(warning: "This replaces the current contents of the database with {$file}.")) {
            return self::FAILURE;
        }

        $this->info('Restoring ...');

        try {
            $isRestored = $this->loadDumpFile(file: $file);
        } catch (Throwable $exception) {
            $this->error('The restore could not run: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (! $isRestored) {
            return self::FAILURE;
        }

        $this->clearApplicationCache();
        $this->printStatus();
        $this->info('Restore finished.');

        return self::SUCCESS;
    }

    private function loadDumpFile(string $file): bool
    {
        $mysql = $this->mysqlCommand(binary: 'mysql');
        $quotedFile = escapeshellarg($file);
        $isCompressed = str_ends_with($file, '.gz');

        if ($isCompressed && Process::run("gzip -t {$quotedFile}")->failed()) {
            $this->error('The backup file is damaged. The database was not changed.');

            return false;
        }

        $result = $this->runWithDatabasePassword(command: $isCompressed ? "gzip -dc {$quotedFile} | {$mysql}" : "{$mysql} < {$quotedFile}");

        if ($result->failed()) {
            $this->error('The restore failed: '.trim($result->errorOutput()));

            return false;
        }

        return true;
    }

    private function takeBackup(): bool
    {
        if ($this->option('no-backup')) {
            $this->warn('Backup skipped (--no-backup).');

            return true;
        }

        try {
            return $this->writeBackupFile();
        } catch (Throwable $exception) {
            $this->error('The backup could not run: '.$exception->getMessage());
            $this->error('Nothing was reset. Use --no-backup only if you have your own backup.');

            return false;
        }
    }

    private function writeBackupFile(): bool
    {
        $this->protectBackupDirectory(directory: storage_path(self::BACKUP_ROOT));
        $this->protectBackupDirectory(directory: storage_path(self::BACKUP_DIRECTORY));

        $file = storage_path(self::BACKUP_DIRECTORY.'/'.$this->databaseConfig()['database'].'-before-reset-'.now()->format('Ymd-His').'.sql.gz');
        $quotedFile = escapeshellarg($file);
        $mysqldump = $this->mysqlCommand(binary: 'mysqldump', options: '--single-transaction --no-tablespaces --routines --triggers');

        $this->info("Backing up to {$file} ...");

        for ($attempt = 1; $attempt <= self::BACKUP_ATTEMPTS; $attempt++) {
            $result = $this->runWithDatabasePassword(command: "{$mysqldump} | gzip > {$quotedFile}");

            if (str_contains(Process::run("gzip -dc {$quotedFile} | tail -n 1")->output(), self::DUMP_COMPLETED_MARKER)) {
                $this->info('Backup done.');

                return true;
            }

            if ($attempt < self::BACKUP_ATTEMPTS) {
                sleep(self::BACKUP_RETRY_SECONDS);
            }
        }

        File::delete($file);
        $this->error('The backup did not complete: '.trim($result->errorOutput()));
        $this->error('Nothing was reset. Use --no-backup only if you have your own backup.');

        return false;
    }

    private function protectBackupDirectory(string $directory): void
    {
        File::ensureDirectoryExists($directory);

        foreach (['.htaccess' => self::DENY_ALL_HTACCESS, 'index.html' => ''] as $file => $contents) {
            if (! File::exists($directory.'/'.$file)) {
                File::put($directory.'/'.$file, $contents);
            }
        }
    }

    private function runWithDatabasePassword(string $command): mixed
    {
        return Process::forever()->env(['MYSQL_PWD' => (string) ($this->databaseConfig()['password'] ?? '')])->run($command);
    }

    private function mysqlCommand(string $binary, string $options = ''): string
    {
        $config = $this->databaseConfig();
        $connectionArguments = empty($config['unix_socket'])
            ? '-h '.escapeshellarg((string) $config['host']).' -P '.escapeshellarg((string) ($config['port'] ?? 3306))
            : '--socket='.escapeshellarg((string) $config['unix_socket']);

        return trim(escapeshellarg($this->resolveBinary(binary: $binary))." {$connectionArguments} -u ".escapeshellarg((string) $config['username'])." {$options}").' '.escapeshellarg((string) $config['database']);
    }

    private function resolveBinary(string $binary): string
    {
        foreach (self::MYSQL_BINARY_DIRECTORIES as $directory) {
            if (is_executable($directory.'/'.$binary)) {
                return $directory.'/'.$binary;
            }
        }

        return $binary;
    }

    private function isConfirmed(string $warning): bool
    {
        $isDisposable = app()->environment(self::DISPOSABLE_ENVIRONMENTS);

        if ($isDisposable && $this->option('yes')) {
            return true;
        }

        $this->newLine();
        $this->warn($warning);

        $expectedAnswer = $isDisposable ? 'yes' : (string) $this->databaseConfig()['database'];

        if ($this->ask("Type {$expectedAnswer} to continue") === $expectedAnswer) {
            return true;
        }

        $this->error('Cancelled. Nothing was changed.');

        return false;
    }

    private function clearApplicationCache(): void
    {
        if ($this->callSilently('cache:clear') === self::SUCCESS) {
            $this->info('Application cache cleared.');

            return;
        }

        $this->warn('Could not clear the cache. Run php artisan cache:clear manually.');
    }

    private function printStatus(): void
    {
        $config = $this->databaseConfig();
        $existingTables = array_merge($this->baseTables(), array_column(Schema::getViews($config['database']), 'name'));
        $rows = [];

        foreach (array_intersect(self::STATUS_COUNT_TABLES, $existingTables) as $table) {
            $rows[] = [$table, $this->tableQuery(table: $table)->count()];
        }

        foreach (self::STATUS_SUM_COLUMNS as $sum) {
            if (in_array($sum['table'], $existingTables, true) && Schema::hasColumn($sum['table'], $sum['column'])) {
                $rows[] = [$sum['label'], round((float) $this->tableQuery(table: $sum['table'])->sum($sum['column']), 2)];
            }
        }

        $this->newLine();
        $this->line("Database: {$config['database']} on {$config['host']} (APP_ENV: ".app()->environment().', APP_URL: '.config('app.url').')');
        $this->table(['Item', 'Value'], $rows);
    }

    private function baseTables(): array
    {
        return array_column(Schema::getTables($this->databaseConfig()['database']), 'name');
    }

    private function databaseConfig(): array
    {
        return DB::connection()->getConfig();
    }

    private function tableQuery(string $table): Builder
    {
        return DB::table($table);
    }
}
