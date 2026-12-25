<?php

use Alimrun\Ledger\Facades\Ledger;
use Alimrun\Ledger\Models\Account;
use Alimrun\Ledger\Support\Amount;
use Alimrun\Ledger\Support\Table;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Services\New\Ledger\LedgerPostingService;
use App\Traits\MigrationReplacementTrait;
use Brick\Math\BigDecimal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    use MigrationReplacementTrait;

    private const ALLOW_SELLER_ON_REFUNDS_PAYABLE = '2026_10_30_120000_allow_seller_party_on_refunds_payable_ledger_account';

    private const ADD_LOYALTY_NOT_CONVERTED_ACCOUNT = '2026_11_09_161100_add_loyalty_points_not_converted_ledger_account';

    private const REMOVE_UNUSED_EXPENSE_ACCOUNTS = '2026_11_09_181615_remove_unused_expense_ledger_accounts';

    private const FIX_DATA_GAPS = '2026_10_21_100000_fix_ledger_and_transaction_data_gaps';

    private const DROP_LEDGER_BACKUP_TABLES = '2026_10_19_142400_drop_ledger_backup_tables';

    private const REFUNDS_PAYABLE_PARTY_TYPES = [LedgerAccount::PARTY_CUSTOMER, LedgerAccount::PARTY_SELLER];

    private const UNUSED_EXPENSE_ACCOUNTS = [
        '5401' => 'Salaries',
        '5402' => 'Hosting and infrastructure',
        '5403' => 'Customer support',
        '5404' => 'Marketing outside discounts',
        '5405' => 'Rent and administration',
        '5406' => 'Legal and compliance',
        '5400' => 'Operating expenses',
        '5300' => 'Payment gateway fees',
    ];

    private const UPGRADE_RECONCILER = 'v16.7_upgrade';

    private const AUTOMATIC_RESOLUTION_NOTE = 'Balances agree again.';

    private const WALKING_CUSTOMER_PARTY = [LedgerAccount::PARTY_CUSTOMER, '0'];

    private const ADMIN_WALLET_FIGURES = [
        'inhouse_earning' => ['accounts' => [LedgerAccount::INHOUSE_SALES], 'label' => 'in-house earning'],
        'commission_earned' => ['accounts' => [LedgerAccount::COMMISSION_REVENUE, LedgerAccount::AUCTION_COMMISSION_REVENUE], 'label' => 'commission earned'],
        'delivery_charge_earned' => ['accounts' => [LedgerAccount::SHIPPING_REVENUE], 'label' => 'delivery charge earned'],
        'pending_amount' => ['accounts' => [LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS], 'label' => 'pending amount'],
        'total_tax_collected' => ['accounts' => [LedgerAccount::TAX_PAYABLE], 'label' => 'tax collected'],
    ];

    private const SUBJECT_LABELS = [
        'total_earning' => 'withdrawable balance net of cash-order commission and approved refunds',
        'collected_cash' => 'cash collected by the vendor, including POS sales',
        'cash_in_hand' => 'cash in hand',
        'pending_withdraw' => 'pending withdrawal',
        'current_balance' => 'wallet balance',
        'wallet_balance' => 'wallet balance',
    ];

    private const PARTY_LABELS = [
        LedgerAccount::PARTY_SELLER => 'vendor',
        LedgerAccount::PARTY_DELIVERY_MAN => 'delivery man',
        LedgerAccount::PARTY_CUSTOMER => 'customer',
    ];

    private const LEDGER_BACKUP_DIRECTORY = 'app/db-backups/ledger';

    private const LEDGER_BACKUP_CHUNK = 1000;

    private const DENY_ALL_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    public function up(): void
    {
        if (! Schema::hasTable(Table::name('accounts'))) {
            return;
        }

        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ALLOW_SELLER_ON_REFUNDS_PAYABLE, step: fn () => $this->allowSellerPartyOnRefundsPayable());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_LOYALTY_NOT_CONVERTED_ACCOUNT, step: fn () => $this->addLoyaltyPointsNotConvertedAccount());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::REMOVE_UNUSED_EXPENSE_ACCOUNTS, step: fn () => $this->removeUnusedExpenseAccounts());

        $this->runUnlessReplacedMigrationRan(replacedMigration: self::FIX_DATA_GAPS, step: function (): void {
            DB::transaction(function (): void {
                $this->alignAdminWalletFigures();
                $this->keepUpgradeAlignmentsOpen();
            });
        });

        $this->runUnlessReplacedMigrationRan(replacedMigration: self::DROP_LEDGER_BACKUP_TABLES, step: fn () => $this->exportAndDropLedgerBackupTables());
    }

    public function down(): void {}

    private function allowSellerPartyOnRefundsPayable(): void
    {
        $refundsPayable = Account::query()->where('code', LedgerAccount::REFUNDS_PAYABLE)->first();

        if ($refundsPayable === null) {
            return;
        }

        $partyTypes = array_values(array_unique([...($refundsPayable->partyTypes() ?? []), ...self::REFUNDS_PAYABLE_PARTY_TYPES]));
        Account::query()->whereKey($refundsPayable->getKey())->update(['party_types' => implode(',', $partyTypes)]);
    }

    private function addLoyaltyPointsNotConvertedAccount(): void
    {
        $table = Table::name('accounts');

        if (DB::table($table)->where('code', LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED)->exists()) {
            return;
        }

        DB::table($table)->insert([
            'code' => LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED,
            'name' => 'Loyalty points not yet converted',
            'type' => 'asset',
            'normal_side' => 'debit',
            'party_types' => LedgerAccount::PARTY_CUSTOMER,
            'is_group' => 0,
            'is_system' => 0,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function removeUnusedExpenseAccounts(): void
    {
        $table = Table::name('accounts');

        foreach (array_keys(self::UNUSED_EXPENSE_ACCOUNTS) as $code) {
            $account = DB::table($table)->where('code', $code)->first();

            if ($account === null || $this->isAccountInUse(accountId: $account->id)) {
                continue;
            }

            DB::table($table)->where('id', $account->id)->delete();
        }
    }

    private function isAccountInUse(int $accountId): bool
    {
        return DB::table(Table::name('entries'))->where('account_id', $accountId)->exists()
            || DB::table(Table::name('balances'))->where('account_id', $accountId)->exists()
            || DB::table(Table::name('accounts'))->where('parent_id', $accountId)->exists();
    }

    private function alignAdminWalletFigures(): void
    {
        $adminWallet = $this->archivedAdminWallet();

        if ($adminWallet === null) {
            Log::info('v16.7 upgrade: no v16.6.1 admin wallet found, admin figures not aligned');

            return;
        }

        $postingService = app(LedgerPostingService::class);

        foreach (self::ADMIN_WALLET_FIGURES as $column => $figure) {
            $oldFigure = Amount::of((string) $adminWallet->{$column});
            $ledgerFigure = Ledger::balance(accounts: $figure['accounts']);
            $difference = $oldFigure->minus($ledgerFigure);
            $accountCode = $figure['accounts'][0];
            $party = $accountCode === LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS ? self::WALKING_CUSTOMER_PARTY : null;

            if ($difference->isZero()) {
                continue;
            }

            $postingService->postUpgradeAlignment(
                accountCode: $accountCode,
                normalSide: 'credit',
                difference: $difference,
                party: $party,
                meta: ['reconciler' => 'admin_wallets', 'subject' => $column, 'old_figure' => (string) $oldFigure, 'ledger_figure' => (string) $ledgerFigure],
            );

            $this->recordAdminWalletAlignment(column: $column, figure: $figure, party: $party, oldFigure: $oldFigure, ledgerFigure: $ledgerFigure, difference: $difference);
        }
    }

    private function archivedAdminWallet(): ?object
    {
        $archiveTable = collect(DB::select(
            "SELECT table_name AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE ? ORDER BY table_name DESC",
            ['ledger\\_bk\\_%\\_admin\\_wallets'],
        ))->pluck('table_name')->first() ?? (Schema::hasTable('admin_wallets') ? 'admin_wallets' : null);

        if ($archiveTable === null) {
            return null;
        }

        return DB::table($archiveTable)->where('admin_id', 1)->orderBy('id')->first();
    }

    private function recordAdminWalletAlignment(string $column, array $figure, ?array $party, BigDecimal $oldFigure, BigDecimal $ledgerFigure, BigDecimal $difference): void
    {
        $subject = 'admin_wallets.'.$column;
        $table = Table::name('reconciliation_issues');

        if (DB::table($table)->where('reconciler', self::UPGRADE_RECONCILER)->where('subject', $subject)->exists()) {
            return;
        }

        $journalNumbers = $this->alignmentJournalNumbers(keyPattern: 'alignment:upgrade:'.$figure['accounts'][0].':%');
        $explanation = sprintf(
            'Upgrade to v16.7: the ledger rebuilt the admin %s from the order, refund and withdrawal history as %s, while the v16.6.1 admin wallet stored %s. A balancing entry of %s was posted against Opening balance equity (journal %s), so the Admin Wallet keeps showing the v16.6.1 figure.%s Review this figure, then close this record.',
            $figure['label'],
            $this->money(amount: $ledgerFigure),
            $this->money(amount: $oldFigure),
            $this->money(amount: $difference->abs()),
            implode(', ', $journalNumbers) ?: 'not found',
            $party === null ? '' : ' Customer order prepayments are kept per customer, so the entry is booked to the walk-in customer (customer 0).',
        );

        DB::table($table)->insert([
            'reconciler' => self::UPGRADE_RECONCILER,
            'subject' => $subject,
            'accounts' => implode(',', $figure['accounts']),
            'party_type' => $party[0] ?? null,
            'party_id' => $party[1] ?? null,
            'expected' => (string) $oldFigure,
            'actual' => (string) $ledgerFigure,
            'difference' => (string) $difference,
            'meta' => json_encode(['explanation' => $explanation, 'source_reconciler' => 'admin_wallets', 'source_subject' => $column, 'alignment_journals' => $journalNumbers]),
            'detected_at' => now(),
            'resolved_at' => null,
            'resolution_note' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function keepUpgradeAlignmentsOpen(): void
    {
        $table = Table::name('reconciliation_issues');

        DB::table($table)
            ->where('reconciler', '<>', self::UPGRADE_RECONCILER)
            ->whereNotNull('resolved_at')
            ->where('resolution_note', self::AUTOMATIC_RESOLUTION_NOTE)
            ->orderBy('id')
            ->get()
            ->each(function (object $issue) use ($table): void {
                $journalNumbers = $this->alignmentJournalNumbers(keyPattern: 'alignment:'.$issue->reconciler.':'.$issue->subject.':'.$issue->party_type.':'.$issue->party_id.':%');

                if ($journalNumbers === []) {
                    return;
                }

                DB::table($table)->where('id', $issue->id)->update([
                    'reconciler' => self::UPGRADE_RECONCILER,
                    'subject' => $issue->reconciler.'.'.$issue->subject,
                    'meta' => json_encode([
                        'explanation' => $this->issueExplanation(issue: $issue, journalNumbers: $journalNumbers),
                        'source_reconciler' => $issue->reconciler,
                        'source_subject' => $issue->subject,
                        'alignment_journals' => $journalNumbers,
                    ]),
                    'resolved_at' => null,
                    'resolution_note' => null,
                    'updated_at' => now(),
                ]);
            });
    }

    private function issueExplanation(object $issue, array $journalNumbers): string
    {
        return sprintf(
            'Upgrade to v16.7: the ledger rebuilt the %s of %s #%s from the order, refund and withdrawal history as %s, while v16.6.1 had stored %s. A balancing entry of %s was posted against Opening balance equity (journal %s), so the balance shown is unchanged. Review this history, then close this record.',
            self::SUBJECT_LABELS[$issue->subject] ?? str_replace('_', ' ', (string) $issue->subject),
            self::PARTY_LABELS[$issue->party_type] ?? (string) $issue->party_type,
            $issue->party_id,
            $this->money(amount: Amount::of((string) $issue->actual)),
            $this->money(amount: Amount::of((string) $issue->expected)),
            $this->money(amount: Amount::of((string) $issue->difference)->abs()),
            implode(', ', $journalNumbers),
        );
    }

    private function alignmentJournalNumbers(string $keyPattern): array
    {
        return DB::table(Table::name('journals'))
            ->where('event', LedgerEvent::OPENING_ALIGNMENT)
            ->where('idempotency_key', 'like', $keyPattern)
            ->orderBy('id')
            ->pluck('number')
            ->filter()
            ->values()
            ->all();
    }

    private function money(BigDecimal $amount): string
    {
        return number_format((float) (string) $amount, 2, '.', ',');
    }

    private function exportAndDropLedgerBackupTables(): void
    {
        $tables = collect(DB::select(
            "SELECT table_name AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE ? ORDER BY table_name",
            ['ledger\\_bk\\_%'],
        ))->pluck('table_name')->all();

        if ($tables === []) {
            return;
        }

        $directory = storage_path(self::LEDGER_BACKUP_DIRECTORY.'/migration-'.now()->format('Ymd_His').'-'.Str::random(16));

        try {
            $this->protectBackupDirectory(directory: dirname($directory, 2));
            $this->protectBackupDirectory(directory: dirname($directory));
            $this->protectBackupDirectory(directory: $directory);
        } catch (Throwable $exception) {
            Log::warning('ledger_bk tables kept, backup directory could not be prepared: '.$exception->getMessage(), ['path' => $directory]);

            return;
        }

        $manifest = ['taken_at' => now()->toDateTimeString(), 'ledger_journals' => DB::table(Table::name('journals'))->count(), 'database' => DB::getDatabaseName(), 'tables' => []];

        foreach ($tables as $table) {
            $path = $directory.'/'.$table.'.jsonl';
            $writtenCount = $this->writeTableToFile(table: $table, path: $path);
            $manifest['tables'][$table] = ['backup_file' => $table.'.jsonl', 'rows' => $writtenCount ?? 0, 'complete' => $writtenCount !== null];

            if ($writtenCount !== null) {
                $this->dropBackedUpTable(table: $table, path: $path, rows: $writtenCount);
            }
        }

        if (File::put($directory.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT)) === false) {
            Log::warning('ledger_bk manifest could not be written', ['path' => $directory]);
        }
    }

    private function writeTableToFile(string $table, string $path): ?int
    {
        if (! Schema::hasColumn($table, 'id')) {
            Log::warning("{$table}: kept, it has no id column to back up in chunks");

            return null;
        }

        $temporaryPath = $path.'.tmp';
        $writtenCount = 0;

        try {
            $handle = fopen($temporaryPath, 'wb');

            if ($handle === false) {
                throw new RuntimeException("{$temporaryPath} could not be opened");
            }

            try {
                DB::table($table)->chunkById(self::LEDGER_BACKUP_CHUNK, function (Collection $chunk) use ($handle, &$writtenCount): void {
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

            $sourceCount = DB::table($table)->count();
            $fileCount = $this->countFileLines(path: $path);
        } catch (Throwable $exception) {
            File::delete($temporaryPath);
            Log::warning("{$table}: kept, backup failed: {$exception->getMessage()}", ['path' => $path]);

            return null;
        }

        if ($fileCount !== $writtenCount || $writtenCount !== $sourceCount) {
            Log::warning("{$table}: kept, backup could not be verified", ['path' => $path, 'source' => $sourceCount, 'written' => $writtenCount, 'file' => $fileCount]);

            return null;
        }

        return $writtenCount;
    }

    private function dropBackedUpTable(string $table, string $path, int $rows): void
    {
        try {
            DB::statement('DROP TABLE `'.str_replace('`', '``', $table).'`');
        } catch (Throwable $exception) {
            Log::warning("{$table}: backed up but not dropped: {$exception->getMessage()}", ['path' => $path]);

            return;
        }

        Log::info("{$table}: dropped after backup", ['path' => $path, 'rows' => $rows]);
    }

    private function countFileLines(string $path): int
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("{$path} could not be re-read");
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
};
