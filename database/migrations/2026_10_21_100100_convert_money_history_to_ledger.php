<?php

use Alimrun\Ledger\Facades\Ledger;
use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Services\AccountService;
use Alimrun\Ledger\Support\Table;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Observers\Ledger\WithdrawRequestLedgerObserver;
use App\Services\New\CurrencyService;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Services\New\RefundRequestService;
use App\Services\New\WalletTransactionService;
use App\Services\New\WithdrawRequestService;
use App\Traits\MigrationBackupTrait;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationBackupTrait;
    use MigrationReplacementTrait;

    private const ADD_ADMIN_COMMISSION_SHARE = '2026_10_18_110000_add_admin_commission_share_to_refund_requests_table';

    private const INSTALL_LEDGER = '2026_10_18_120000_install_ledger_and_convert_existing_transactions';

    private const ADD_PAYMENT_REQUEST_KEYS = '2026_10_19_120700_add_payment_request_and_transaction_keys';

    private const POST_REFUND_TAX_CORRECTIONS = '2026_10_20_100100_post_refund_tax_corrections_to_ledger';

    private const POST_OPEN_ISSUE_CORRECTIONS = '2026_10_20_120000_post_open_ledger_issue_corrections';

    private const POST_REMAINING_FIXES = '2026_10_20_150000_post_remaining_ledger_fixes';

    private const ALIGN_WITH_EXISTING_DATA = '2026_10_20_160000_align_ledger_with_existing_data';

    private const DROP_UNUSED_HISTORY_TABLES = '2026_10_20_170000_drop_unused_wallet_history_tables';

    private const ADD_REFUND_PAYMENT_COLUMNS = '2026_10_20_175000_add_payment_columns_to_refund_requests_table';

    private const ARCHIVE_REPLACED_TABLES = '2026_10_20_180000_archive_tables_replaced_by_ledger';

    private const MOVE_WALLET_HISTORY = '2026_10_20_190000_move_wallet_and_deliveryman_history_to_ledger';

    private const FIX_DATA_GAPS = '2026_10_21_100000_fix_ledger_and_transaction_data_gaps';

    private const SUCCESS_EXIT_CODE = 0;

    private const BACKUP_PREFIX = 'ledger_bk_';

    private const MANIFEST_DIRECTORY = 'app/ledger-backups';

    private const UNUSED_HISTORY_TABLES = ['admin_wallet_histories', 'seller_wallet_histories', 'customer_wallet_histories', 'customer_wallets'];

    private const REPLACED_TABLES = ['transactions', 'admin_wallets', 'refund_transactions'];

    private const WALLET_TABLE = 'wallet_transactions';

    private const CASH_TABLE = 'delivery_man_transactions';

    private const WALLET_TYPES_BY_EVENT = [
        LedgerEvent::ORDER_PAID => 'order_place',
        LedgerEvent::REFUND_APPROVED => 'order_refund',
        LedgerEvent::REFUND_PAID_TO_WALLET => 'order_refund',
        LedgerEvent::WALLET_TOPUP => 'add_fund',
        LedgerEvent::WALLET_ADMIN_CREDIT => 'add_fund_by_admin',
        LedgerEvent::REFERRAL_EARNED => 'add_fund_by_admin',
        LedgerEvent::LOYALTY_CONVERTED => 'loyalty_point',
        LedgerEvent::WALLET_ORDER_DUE_PAID => 'due_payment_for_order',
        LedgerEvent::WALLET_ORDER_AMOUNT_RETURNED => 'return_order_amount_by_admin',
        LedgerEvent::AUCTION_ENTRY_FEE => 'auction_entry_fee',
        LedgerEvent::AUCTION_CLAIM_PAID => 'auction_claim_payment',
        LedgerEvent::AUCTION_COMMISSION_PAID => 'auction_commission_payment',
        LedgerEvent::OPENING_BALANCE => 'opening_balance',
        LedgerEvent::OPENING_ALIGNMENT => 'opening_balance',
    ];

    private const CLOSED_ORDER_STATUSES = ['canceled', 'failed', 'returned'];

    private const HOLD_STATUS = 'hold';

    private const CANCELED_STATUS = 'canceled';

    private const AUCTION_WALLET_TYPES = ['auction_entry_fee', 'auction_claim_payment', 'auction_commission_payment'];

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_ADMIN_COMMISSION_SHARE, step: fn () => $this->addAdminCommissionShareColumn());
        $this->addPlatformCouponShareColumn();

        if (! Schema::hasTable(Table::name('journals')) || $this->isWalletHistoryAlreadyInLedger()) {
            return;
        }

        if ($this->hasNoLegacyMoneyHistory()) {
            $this->moveWalletAndCashHistoryToLedger();

            return;
        }

        $this->runUnlessReplacedMigrationRan(replacedMigration: self::INSTALL_LEDGER, step: fn () => $this->installLedgerAndBackfill());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_PAYMENT_REQUEST_KEYS, step: fn () => $this->addPaymentRequestAndTransactionKeys());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::POST_REFUND_TAX_CORRECTIONS, step: fn () => $this->postRefundTaxCorrections());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::POST_OPEN_ISSUE_CORRECTIONS, step: fn () => $this->postOrderAndLoyaltyCorrections());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::POST_REMAINING_FIXES, step: fn () => $this->postRefundBackfillAndRedateWalletJournals());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ALIGN_WITH_EXISTING_DATA, step: fn () => DB::transaction(fn () => $this->runLedgerSetup()));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::DROP_UNUSED_HISTORY_TABLES, step: fn () => $this->dropUnusedHistoryTables());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_REFUND_PAYMENT_COLUMNS, step: fn () => $this->addRefundPaymentColumns());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ARCHIVE_REPLACED_TABLES, step: fn () => $this->archiveTablesReplacedByLedger());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::MOVE_WALLET_HISTORY, step: fn () => $this->moveWalletAndCashHistoryToLedger());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::FIX_DATA_GAPS, step: fn () => $this->fixLedgerAndTransactionDataGaps());
    }

    public function down(): void
    {
        if (Schema::hasColumn('refund_requests', 'payment_method')) {
            Schema::table('refund_requests', function (Blueprint $table) {
                $table->dropColumn(['payment_method', 'payment_status']);
            });
        }

        if (Schema::hasColumn('refund_requests', 'admin_commission_share')) {
            Schema::table('refund_requests', function (Blueprint $table) {
                $table->dropColumn('admin_commission_share');
            });
        }
    }

    private function isWalletHistoryAlreadyInLedger(): bool
    {
        return Schema::hasView(self::WALLET_TABLE);
    }

    private function hasNoLegacyMoneyHistory(): bool
    {
        return ! Schema::hasTable(self::WALLET_TABLE) && ! Schema::hasTable(self::CASH_TABLE);
    }

    private function addAdminCommissionShareColumn(): void
    {
        if (Schema::hasColumn('refund_requests', 'admin_commission_share')) {
            return;
        }

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->decimal('admin_commission_share', 30, 12)->nullable()->after('amount');
        });
    }

    private function addPlatformCouponShareColumn(): void
    {
        if (Schema::hasColumn('refund_requests', 'platform_coupon_share')) {
            return;
        }

        Schema::table('refund_requests', function (Blueprint $table) {
            $table->decimal('platform_coupon_share', 30, 12)->nullable()->after('admin_commission_share');
        });
    }

    private function installLedgerAndBackfill(): void
    {
        app(AccountService::class)->seed(chart: config('ledger.chart'));
        $this->applyStoreCurrency();

        if (! DB::table(Table::name('journals'))->where('origin', LedgerPostingService::ORIGIN_BACKFILL)->exists()) {
            $this->runRequiredCommand(command: 'ledger:backup-sources');
        }

        $this->runBackfill(domains: []);
    }

    private function applyStoreCurrency(): void
    {
        $currencyCode = app(CurrencyService::class)->getLedgerCurrencyCode();

        if ($currencyCode !== null) {
            config(['ledger.currency' => strtoupper($currencyCode)]);
        }
    }

    private function runRequiredCommand(string $command, array $parameters = []): void
    {
        if (Artisan::call($command, $parameters) !== self::SUCCESS_EXIT_CODE) {
            throw new RuntimeException($command.' failed: '.trim(Artisan::output()));
        }
    }

    private function runBackfill(array $domains): void
    {
        $parameters = $domains === [] ? [] : ['--domain' => $domains];

        if (Artisan::call('ledger:backfill', $parameters) !== self::SUCCESS_EXIT_CODE) {
            Log::warning('ledger:backfill finished with rows it could not post', ['output' => trim(Artisan::output())]);
        }
    }

    private function runLedgerSetup(): void
    {
        if (Artisan::call('ledger:setup') !== self::SUCCESS_EXIT_CODE) {
            Log::warning('ledger:setup finished with problems', ['output' => trim(Artisan::output())]);
        }
    }

    private function addPaymentRequestAndTransactionKeys(): void
    {
        $this->addPrimaryKeyAndIndex(table: 'payment_requests', indexColumn: 'transaction_id', index: 'payment_requests_transaction_id_index', replacedUniqueIndex: null);
        $this->addPrimaryKeyAndIndex(table: 'transactions', indexColumn: 'order_id', index: 'transactions_order_id_index', replacedUniqueIndex: 'transactions_id_unique');
    }

    private function addPrimaryKeyAndIndex(string $table, string $indexColumn, string $index, ?string $replacedUniqueIndex): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $clauses = [];

        if (! $this->hasIndexNamed(table: $table, index: 'PRIMARY')) {
            if ($this->isIdUnique(table: $table)) {
                if ($replacedUniqueIndex !== null && $this->hasIndexNamed(table: $table, index: $replacedUniqueIndex)) {
                    $clauses[] = "DROP INDEX `{$replacedUniqueIndex}`";
                }

                $clauses[] = 'ADD PRIMARY KEY (`id`)';
            } else {
                Log::warning("{$table} primary key skipped: id has NULL or duplicate values");
            }
        }

        if (Schema::hasColumn($table, $indexColumn) && ! $this->hasIndexNamed(table: $table, index: $index)) {
            $clauses[] = "ADD INDEX `{$index}` (`{$indexColumn}`)";
        }

        if ($clauses !== []) {
            DB::statement("ALTER TABLE `{$table}` ".implode(', ', $clauses));
        }
    }

    private function hasIndexNamed(string $table, string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('index_name', $index)
            ->exists();
    }

    private function isIdUnique(string $table): bool
    {
        $stats = DB::table($table)->selectRaw('COUNT(*) AS total_rows, COUNT(id) AS id_rows, COUNT(DISTINCT id) AS distinct_ids')->first();

        return (int) $stats->total_rows === (int) $stats->id_rows && (int) $stats->id_rows === (int) $stats->distinct_ids;
    }

    private function postRefundTaxCorrections(): void
    {
        if (! Schema::hasTable('refund_requests')) {
            return;
        }

        $observer = app(RefundRequestLedgerObserver::class);

        app(RefundRequestService::class)->chunkForLedgerBackfill(
            callback: fn (Collection $refunds) => $refunds->each(fn (Model $refund) => $observer->recordRefundTaxCorrection(refund: $refund, origin: LedgerPostingService::ORIGIN_BACKFILL)),
        );
    }

    private function postOrderAndLoyaltyCorrections(): void
    {
        $this->runBackfill(domains: ['orders', 'loyalty']);

        $postingService = app(LedgerPostingService::class);

        foreach ($postingService->getKeysByEvent(event: LedgerEvent::LOYALTY_CONVERTED) as $conversionKey) {
            $postingService->postLoyaltyConversionCorrection(conversionKey: $conversionKey);
        }
    }

    private function postRefundBackfillAndRedateWalletJournals(): void
    {
        $this->runBackfill(domains: ['refunds']);

        $postingService = app(LedgerPostingService::class);

        app(WalletTransactionService::class)->chunkForLedgerBackfill(
            callback: fn (Collection $rows) => $rows->each(fn (Model $row) => $postingService->redateJournal(key: 'wallet:'.$row->transaction_id, occurredAt: (string) $row->getRawOriginal('created_at'))),
        );
    }

    private function dropUnusedHistoryTables(): void
    {
        foreach (self::UNUSED_HISTORY_TABLES as $table) {
            if (Schema::hasTable($table) && ! DB::table($table)->exists()) {
                Schema::drop($table);
            }
        }
    }

    private function addRefundPaymentColumns(): void
    {
        if (! Schema::hasColumn('refund_requests', 'payment_method')) {
            Schema::table('refund_requests', function (Blueprint $table) {
                $table->string('payment_method')->nullable()->after('payment_info');
                $table->string('payment_status')->nullable()->after('payment_method');
            });
        }

        if (! Schema::hasTable('refund_transactions')) {
            return;
        }

        DB::table('refund_transactions')->whereNotNull('refund_id')->orderBy('id')->each(function (object $transaction): void {
            DB::table('refund_requests')->where('id', $transaction->refund_id)->update([
                'payment_method' => $transaction->payment_method,
                'payment_status' => $transaction->payment_status,
            ]);
        });
    }

    private function archiveTablesReplacedByLedger(): void
    {
        $stamp = Carbon::now()->format('Ymd_His');
        $archived = [];

        foreach (self::REPLACED_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $archived += $this->archiveTable(table: $table, stamp: $stamp);
        }

        $this->writeManifest(stamp: $stamp, tables: $archived);
    }

    private function archiveTable(string $table, string $stamp): array
    {
        $rows = DB::table($table)->count();
        $backup = self::BACKUP_PREFIX.$stamp.'_'.$table;
        Schema::rename($table, $backup);

        return [$table => ['backup_table' => $backup, 'rows' => $rows, 'complete' => DB::table($backup)->count() === $rows]];
    }

    private function writeManifest(string $stamp, array $tables): void
    {
        if ($tables === []) {
            return;
        }

        File::ensureDirectoryExists(storage_path(self::MANIFEST_DIRECTORY));
        File::put(storage_path(self::MANIFEST_DIRECTORY.'/'.$stamp.'.json'), json_encode([
            'taken_at' => Carbon::now()->toDateTimeString(),
            'ledger_journals' => DB::table(Table::name('journals'))->count(),
            'tables' => $tables,
        ], JSON_PRETTY_PRINT));
    }

    private function moveWalletAndCashHistoryToLedger(): void
    {
        $this->ensureLoyaltyPointsNotConvertedAccount();

        $stamp = Carbon::now()->format('Ymd_His');
        $archived = [];

        if ($this->isBaseTable(table: self::WALLET_TABLE)) {
            $this->postMissingWalletRows();
            $this->copyWalletFactsToJournals();
            $archived += $this->archiveIfCovered(table: self::WALLET_TABLE, stamp: $stamp, missing: $this->countUncoveredWalletRows());
        }

        if ($this->isBaseTable(table: self::CASH_TABLE)) {
            $this->postMissingCashRows();
            $this->copyCashFactsToJournals();
            $archived += $this->archiveIfCovered(table: self::CASH_TABLE, stamp: $stamp, missing: $this->countUncoveredCashRows());
        }

        if (! Schema::hasTable(self::WALLET_TABLE)) {
            DB::statement($this->walletViewSql());
        }

        if (! Schema::hasTable(self::CASH_TABLE)) {
            DB::statement($this->cashViewSql());
        }

        $this->writeManifest(stamp: $stamp, tables: $archived);
    }

    private function ensureLoyaltyPointsNotConvertedAccount(): void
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

    private function isBaseTable(string $table): bool
    {
        return DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('TABLE_TYPE', 'BASE TABLE')
            ->exists();
    }

    private function postMissingWalletRows(): void
    {
        $postingService = app(LedgerPostingService::class);

        DB::table(self::WALLET_TABLE)
            ->whereNotIn('transaction_type', LedgerPostingService::WALLET_POSTED_ELSEWHERE)
            ->whereNotExists(fn ($journal) => $this->walletJournalMatch(journal: $journal))
            ->orderBy('id')
            ->each(fn (object $row) => $postingService->postWalletTransaction(walletRow: (array) $row, origin: LedgerPostingService::ORIGIN_BACKFILL));
    }

    private function walletJournalMatch(Builder $journal): Builder
    {
        return $journal->from(Table::name('journals'))
            ->where(fn (Builder $match) => $match
                ->whereColumn('transaction_ref', self::WALLET_TABLE.'.transaction_id')
                ->orWhere(fn (Builder $source) => $source->where('source_type', 'wallet_transaction')->whereColumn('source_id', self::WALLET_TABLE.'.id')));
    }

    private function copyWalletFactsToJournals(): void
    {
        DB::statement('UPDATE '.Table::name('journals').' j JOIN '.self::WALLET_TABLE." w ON j.transaction_ref = w.transaction_id OR (j.source_type = 'wallet_transaction' AND j.source_id = w.id)"
            .' SET j.transaction_ref = COALESCE(j.transaction_ref, w.transaction_id),'
            ." j.meta = JSON_MERGE_PATCH(COALESCE(j.meta, JSON_OBJECT()), JSON_OBJECT('wallet_transaction_id', w.transaction_id, 'wallet_type', w.transaction_type, 'reference', w.reference))");
    }

    private function countUncoveredWalletRows(): int
    {
        return DB::table(self::WALLET_TABLE)
            ->whereNotIn('transaction_type', LedgerPostingService::WALLET_POSTED_ELSEWHERE)
            ->where(fn ($row) => $row->where('credit', '!=', 0)->orWhere('debit', '!=', 0))
            ->whereNotExists(fn ($journal) => $this->walletJournalMatch(journal: $journal))
            ->count();
    }

    private function postMissingCashRows(): void
    {
        $postingService = app(LedgerPostingService::class);

        DB::table(self::CASH_TABLE)
            ->where('transaction_type', DeliveryManTransactionService::TYPE_CASH_IN_HAND)
            ->whereNotExists(fn ($journal) => $journal->from(Table::name('journals'))
                ->where('source_type', 'delivery_man_transaction')
                ->whereColumn('source_id', self::CASH_TABLE.'.id'))
            ->orderBy('id')
            ->each(fn (object $row) => $postingService->postCashCollected(collection: [
                'id' => $row->id,
                'transaction_id' => $row->transaction_id,
                'delivery_man_id' => $row->delivery_man_id,
                'amount' => (string) $row->credit,
                'collected_by' => $row->user_type === DeliveryManTransactionService::USER_TYPE_ADMIN ? LedgerPostingService::OWNER_ADMIN : LedgerPostingService::OWNER_VENDOR,
                'collector_id' => $row->user_id,
                'collected_at' => (string) $row->created_at,
            ], origin: LedgerPostingService::ORIGIN_BACKFILL));
    }

    private function copyCashFactsToJournals(): void
    {
        DB::statement('UPDATE '.Table::name('journals').' j JOIN '.self::CASH_TABLE." d ON j.source_type = 'delivery_man_transaction' AND j.source_id = d.id"
            .' SET j.transaction_ref = COALESCE(j.transaction_ref, d.transaction_id),'
            ." j.meta = JSON_MERGE_PATCH(COALESCE(j.meta, JSON_OBJECT()), JSON_OBJECT('transaction_id', d.transaction_id, 'collected_by', d.user_type, 'collector_id', CAST(d.user_id AS CHAR)))");
    }

    private function countUncoveredCashRows(): int
    {
        return DB::table(self::CASH_TABLE)
            ->where('transaction_type', DeliveryManTransactionService::TYPE_CASH_IN_HAND)
            ->whereNotExists(fn ($journal) => $journal->from(Table::name('journals'))
                ->where('source_type', 'delivery_man_transaction')
                ->whereColumn('source_id', self::CASH_TABLE.'.id'))
            ->count();
    }

    private function archiveIfCovered(string $table, string $stamp, int $missing): array
    {
        if ($missing > 0) {
            Log::warning($table.' kept: rows not found in the ledger', ['missing' => $missing]);

            return [];
        }

        return $this->archiveTable(table: $table, stamp: $stamp);
    }

    private function walletViewSql(): string
    {
        $journals = Table::name('journals');
        $entries = Table::name('entries');
        $accounts = Table::name('accounts');
        $bonus = "(SELECT COALESCE(SUM(b.debit), 0) FROM {$entries} b WHERE b.journal_id = j.id AND b.tag = '".LedgerTag::BONUS."')";
        $active = fn (string $alias): string => "{$alias}.reversal_of_id IS NULL AND NOT EXISTS (SELECT 1 FROM {$journals} r_{$alias} WHERE r_{$alias}.reversal_of_id = {$alias}.id)";
        $posOrder = "EXISTS (SELECT 1 FROM orders o WHERE o.id = j.source_id AND o.order_type = 'POS')";
        $referenceByEvent = "CASE j.event WHEN '".LedgerEvent::REFERRAL_EARNED."' THEN 'earned_by_referral'"
            ." WHEN '".LedgerEvent::ORDER_PAID."' THEN CASE WHEN {$posOrder} THEN 'order_place_in_pos' ELSE 'order payment' END"
            ." WHEN '".LedgerEvent::REFUND_APPROVED."' THEN 'order_refund' WHEN '".LedgerEvent::REFUND_PAID_TO_WALLET."' THEN 'order_refund' END";
        $typeByEvent = implode(' ', array_map(fn (string $event, string $type): string => "WHEN '{$event}' THEN '{$type}'", array_keys(self::WALLET_TYPES_BY_EVENT), self::WALLET_TYPES_BY_EVENT));
        $running = "(SELECT COALESCE(SUM(p.credit - p.debit), 0) FROM {$entries} p JOIN {$journals} pj ON pj.id = p.journal_id"
            .' WHERE p.account_id = e.account_id AND p.party_type = e.party_type AND p.party_id = e.party_id AND '.$active('pj')
            .' AND (pj.occurred_at < j.occurred_at OR (pj.occurred_at = j.occurred_at AND p.id <= e.id)))';

        return 'CREATE OR REPLACE VIEW '.self::WALLET_TABLE.' AS SELECT'
            .' e.id AS id,'
            .' CAST(e.party_id AS UNSIGNED) AS user_id,'
            ." CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.wallet_transaction_id')), j.transaction_ref, j.number) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS transaction_id,"
            ." CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.reference')), {$referenceByEvent}) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS reference,"
            ." CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.wallet_type')), CASE j.event {$typeByEvent} ELSE j.event END) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS transaction_type,"
            .' j.segment AS business_module,'
            ." e.credit - {$bonus} AS credit,"
            .' e.debit AS debit,'
            ." {$bonus} AS admin_bonus,"
            ." {$running} AS balance,"
            .' j.payment_method AS payment_method,'
            .' j.occurred_at AS created_at,'
            .' j.occurred_at AS updated_at'
            ." FROM {$entries} e"
            ." JOIN {$accounts} a ON a.id = e.account_id AND a.code = '".LedgerAccount::CUSTOMER_WALLET."'"
            ." JOIN {$journals} j ON j.id = e.journal_id"
            ." WHERE e.party_type = '".LedgerAccount::PARTY_CUSTOMER."' AND e.party_id NOT LIKE 'guest:%' AND ".$active('j');
    }

    private function cashViewSql(): string
    {
        $journals = Table::name('journals');
        $entries = Table::name('entries');
        $accounts = Table::name('accounts');
        $active = fn (string $alias): string => "{$alias}.reversal_of_id IS NULL AND NOT EXISTS (SELECT 1 FROM {$journals} r_{$alias} WHERE r_{$alias}.reversal_of_id = {$alias}.id)";
        $vendorCollector = "(SELECT o.party_id FROM {$entries} o WHERE o.journal_id = j.id AND o.party_type = '".LedgerAccount::PARTY_SELLER."' LIMIT 1)";
        $running = "(SELECT COALESCE(SUM(p.credit - p.debit), 0) FROM {$entries} p JOIN {$journals} pj ON pj.id = p.journal_id"
            ." WHERE p.account_id = e.account_id AND p.party_type = e.party_type AND p.party_id = e.party_id AND pj.event = '".LedgerEvent::CASH_COLLECTED."' AND ".$active('pj')
            .' AND (pj.occurred_at < j.occurred_at OR (pj.occurred_at = j.occurred_at AND p.id <= e.id)))';

        return 'CREATE OR REPLACE VIEW '.self::CASH_TABLE.' AS SELECT'
            .' e.id AS id,'
            .' CAST(e.party_id AS UNSIGNED) AS delivery_man_id,'
            ." CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.collector_id')), {$vendorCollector}, '1') AS UNSIGNED) AS user_id,"
            ." CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.collected_by')), CASE WHEN {$vendorCollector} IS NULL THEN 'admin' ELSE 'seller' END) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS user_type,"
            ." CONVERT(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(j.meta, '$.transaction_id')), j.transaction_ref, j.number) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS transaction_id,"
            .' e.debit AS debit,'
            .' e.credit AS credit,'
            ." CONVERT('".DeliveryManTransactionService::TYPE_CASH_IN_HAND."' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS transaction_type,"
            ." {$running} AS balance,"
            .' j.occurred_at AS created_at,'
            .' j.occurred_at AS updated_at'
            ." FROM {$entries} e"
            ." JOIN {$accounts} a ON a.id = e.account_id AND a.code = '".LedgerAccount::CASH_HELD_BY_DELIVERY_MEN."'"
            ." JOIN {$journals} j ON j.id = e.journal_id"
            ." WHERE e.party_type = '".LedgerAccount::PARTY_DELIVERY_MAN."' AND j.event = '".LedgerEvent::CASH_COLLECTED."' AND ".$active('j');
    }

    private function fixLedgerAndTransactionDataGaps(): void
    {
        if (Schema::hasView(self::WALLET_TABLE)) {
            DB::statement($this->walletViewSql());
        }

        $this->fillWalletJournalSegments();
        $this->repostDeliverymanPayoutsBookedToVendors();
        $this->correctAuctionCommissionOwners();
        $this->postCollectedAuctionEntryFees();
        $this->cancelHoldRowsOfClosedOrders();
        $this->normaliseOrderTransactionAmounts();
        $this->runLedgerSetup();
    }

    private function fillWalletJournalSegments(): void
    {
        $journals = Table::name('journals');
        $entries = Table::name('entries');
        $walletType = "JSON_UNQUOTE(JSON_EXTRACT(meta, '$.wallet_type'))";
        $auctionTypes = "'".implode("', '", self::AUCTION_WALLET_TYPES)."'";
        $segment = "CASE WHEN {$walletType} IN ({$auctionTypes}) OR event LIKE 'auction.%' THEN '".BusinessModule::AUCTION."' ELSE '".BusinessModule::RETAIL."' END";

        DB::transaction(function () use ($journals, $entries, $segment): void {
            DB::statement("UPDATE {$journals} SET segment = {$segment} WHERE source_type = 'wallet_transaction' AND segment IS NULL");
            DB::statement("UPDATE {$entries} e JOIN {$journals} j ON j.id = e.journal_id SET e.segment = j.segment WHERE j.source_type = 'wallet_transaction' AND e.segment IS NULL AND j.segment IS NOT NULL");
        });
    }

    private function repostDeliverymanPayoutsBookedToVendors(): void
    {
        $requests = DB::table('withdraw_requests')->whereNotNull('delivery_man_id')->whereNotNull('seller_id')->pluck('id');

        if ($requests->isEmpty()) {
            return;
        }

        $observer = app(WithdrawRequestLedgerObserver::class);
        $withdrawRequestService = app(WithdrawRequestService::class);

        foreach ($requests as $requestId) {
            DB::transaction(function () use ($requestId, $observer, $withdrawRequestService): void {
                Journal::query()
                    ->where('source_type', 'withdraw_request')
                    ->where('source_id', $requestId)
                    ->where('idempotency_key', 'like', 'payout:seller:%')
                    ->whereNull('reversal_of_id')
                    ->whereDoesntHave('reversal')
                    ->get()
                    ->each(fn (Journal $journal) => Ledger::reverse(journal: $journal, reason: 'deliveryman payout was booked to the vendor'));

                $observer->recordPayout($withdrawRequestService->find(id: $requestId, relations: []), LedgerPostingService::ORIGIN_BACKFILL);
            });
        }
    }

    private function correctAuctionCommissionOwners(): void
    {
        if (! Schema::hasTable('auction_transactions') || ! Schema::hasTable('auction_products')) {
            return;
        }

        $wrongRows = DB::table('auction_transactions as t')
            ->join('auction_products as p', 'p.id', '=', 't.auction_product_id')
            ->where('t.type', 'commission_payment')
            ->where('t.payment_method', 'wallet')
            ->where('p.owner_type', 'seller')
            ->whereColumn('t.user_id', '<>', 'p.owner_id');

        if (! $wrongRows->exists()) {
            return;
        }

        if (! $this->backUpRows(table: 'auction_transactions', rows: (clone $wrongRows)->select('t.*')->get())) {
            Log::warning('auction_transactions: commission owner correction skipped, backup failed');

            return;
        }

        $wrongRows->update(['t.user_id' => DB::raw('p.owner_id')]);
    }

    private function postCollectedAuctionEntryFees(): void
    {
        if (! Schema::hasTable('auction_transactions')) {
            return;
        }

        $postingService = app(LedgerPostingService::class);

        DB::table('auction_transactions')
            ->where('type', 'entry_fee')
            ->where('payment_method', '<>', 'wallet')
            ->where('payment_status', 'paid')
            ->orderBy('id')
            ->each(fn (object $fee): string => $postingService->postAuctionEntryFeeCollected(
                fee: ['id' => $fee->id, 'amount' => (float) $fee->amount, 'payment_method' => $fee->payment_method, 'paid_at' => $fee->updated_at],
                origin: LedgerPostingService::ORIGIN_BACKFILL,
            ));
    }

    private function cancelHoldRowsOfClosedOrders(): void
    {
        $orphanHolds = DB::table('order_transactions as ot')
            ->join('orders as o', 'o.id', '=', 'ot.order_id')
            ->where('ot.status', self::HOLD_STATUS)
            ->whereIn('o.order_status', self::CLOSED_ORDER_STATUSES);

        if (! $orphanHolds->exists()) {
            return;
        }

        if (! $this->backUpRows(table: 'order_transactions', rows: (clone $orphanHolds)->select('ot.*')->get())) {
            Log::warning('order_transactions: hold cancellation skipped, backup failed');

            return;
        }

        $orphanHolds->update(['ot.status' => self::CANCELED_STATUS]);
    }

    private function normaliseOrderTransactionAmounts(): void
    {
        if (! DB::table('order_transactions')->exists()) {
            return;
        }

        $isBackedUp = true;

        DB::table('order_transactions')->select(['id', 'order_id', 'order_amount', 'seller_amount'])->chunkById(
            count: self::BACKUP_CHUNK,
            callback: function (Collection $chunk) use (&$isBackedUp): bool {
                $isBackedUp = $this->backUpRows(table: 'order_transactions', rows: $chunk);

                return $isBackedUp;
            },
        );

        if (! $isBackedUp) {
            Log::warning('order_transactions: amount normalisation skipped, backup failed');

            return;
        }

        $orderService = app(OrderService::class);

        DB::table('order_transactions')->orderBy('id')->each(function (object $row) use ($orderService): void {
            $order = $orderService->find(id: $row->order_id, relations: ['details']);

            if ($order === null) {
                return;
            }

            $amounts = OrderTransactionService::buildAmounts(order: $order, commission: (float) $row->admin_commission);

            DB::table('order_transactions')->where('id', $row->id)->update([
                'order_amount' => round($amounts['order_amount'], 2),
                'seller_amount' => round($amounts['seller_amount'], 2),
            ]);
        });
    }
};
