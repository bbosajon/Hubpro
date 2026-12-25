<?php

namespace Tests\Feature\Auction;

use App\Enums\LedgerAccount;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Models\SellerWallet;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionCommissionOfflineApprovalRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflineRejectionRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionCommissionSubmittedEvent;
use Modules\Auction\app\Events\AuctionCommissionWalletPaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Listeners\AuctionLedgerBackfillListener;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class CommissionTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const COMMISSION = 25.0;

    private const SELLER_EARNING = 100.0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionCommissionPaymentVerifiedEvent::class, AuctionCommissionSubmittedEvent::class, AuctionPaymentRefundDueEvent::class]);
    }

    #[Test]
    public function a_wallet_settlement_moves_the_commission_out_of_the_seller_earnings(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();

        $outcome = $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);

        $this->assertSame(CommissionService::OUTCOME_OK, $outcome);
        $this->assertSellerWallet(wallet: $wallet, totalEarning: self::SELLER_EARNING - self::COMMISSION, commissionGiven: self::COMMISSION);
        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);

        $payments = $this->commissionPayments($auction);
        $this->assertCount(1, $payments);
        $this->assertSame(CommissionPaymentStatus::PAID, $payments->first()->payment_status);
        $this->assertSame(1, $this->commissionTransactionCount($auction));
    }

    #[Test]
    public function a_settled_commission_blocks_the_next_payment(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);

        $this->assertSame(CommissionService::REASON_ALREADY_PAID, $this->commissionService()->getBlockingReason($auction->fresh()));
        $this->assertSellerWallet(wallet: $wallet, totalEarning: self::SELLER_EARNING - self::COMMISSION, commissionGiven: self::COMMISSION);
    }

    #[Test]
    public function a_repeated_wallet_settlement_takes_the_commission_only_once(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();

        $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);
        $this->payCommissionFromWallet(auction: $auction->fresh(), ownerParams: $ownerParams, wallet: $wallet->fresh());

        $this->assertSame(
            self::SELLER_EARNING - self::COMMISSION,
            (float) $wallet->fresh()->total_earning,
            'The second payFromWallet() took the commission again: admin_commission_given is not re-checked under a lock on the auction row (same race as S-43).',
        );
        $this->assertCount(1, $this->commissionPayments($auction));
    }

    #[Test]
    public function a_wallet_settlement_locks_the_auction_row_before_the_debit(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();

        $queries = $this->recordQueries(fn () => $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet));

        $this->assertGuardedRowLockedBeforeFirstWrite(
            queries: $queries,
            guardedTables: ['auction_products'],
            message: 'payFromWallet() never reads the auction row with select ... for update inside its transaction before the debit, so two concurrent settlements both pass the admin_commission_given check (same race as S-43).',
        );
    }

    #[Test]
    public function an_insufficient_seller_balance_settles_nothing(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction(sellerEarning: 10);

        $outcome = $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);

        $this->assertSame(CommissionService::REASON_INSUFFICIENT_BALANCE, $outcome);
        $this->assertSellerWallet(wallet: $wallet, totalEarning: 10, commissionGiven: 0);
        $this->assertFalse((bool) $auction->fresh()->admin_commission_given);
        $this->assertCount(0, $this->commissionPayments($auction));
    }

    #[Test]
    public function a_commission_is_payable_only_once_the_auction_has_a_buyer_and_an_amount_due(): void
    {
        [$live] = $this->deliveredCodAuction(overrides: ['auction_current_status' => AuctionStatus::LIVE]);
        [$nothingDue] = $this->deliveredCodAuction(overrides: ['admin_commission' => 0]);

        $this->assertSame(CommissionService::REASON_NOT_PAYABLE_STAGE, $this->commissionService()->getBlockingReason($live));
        $this->assertSame(CommissionService::REASON_NOTHING_DUE, $this->commissionService()->getBlockingReason($nothingDue));
    }

    #[Test]
    public function a_replayed_gateway_commission_callback_settles_once(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $paymentData = [
            'is_paid' => 1,
            'payer_id' => $ownerParams['owner_id'],
            'payment_method' => 'stripe',
            'payment_amount' => self::COMMISSION,
            'transaction_id' => 'commission-gateway-'.$auction->id,
            'additional_data' => json_encode(['auction_product_id' => $auction->id, 'base_amount' => self::COMMISSION]),
        ];

        auction_cod_commission_success($paymentData);
        auction_cod_commission_success($paymentData);

        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);
        $this->assertCount(1, $this->commissionPayments($auction));
        $this->assertSame(1, $this->commissionTransactionCount($auction));
        $this->assertSellerWallet(wallet: $wallet, totalEarning: self::SELLER_EARNING, commissionGiven: 0);
        Event::assertDispatchedTimes(AuctionCommissionPaymentVerifiedEvent::class, 1);
    }

    #[Test]
    public function an_offline_commission_is_approved_once(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $this->assertSame(CommissionService::OUTCOME_OK, $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams));
        $paymentId = (int) $this->commissionPayments($auction)->first()->id;

        $firstApproval = $this->approveOfflineCommission(paymentId: $paymentId);
        $secondApproval = $this->approveOfflineCommission(paymentId: $paymentId);

        $this->assertSame(CommissionService::OUTCOME_OK, $firstApproval);
        $this->assertSame(CommissionService::REASON_NOT_PENDING, $secondApproval);
        $this->assertSame(CommissionPaymentStatus::APPROVED, $this->commissionPayments($auction)->first()->payment_status);
        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);
        $this->assertSame(1, $this->commissionTransactionCount($auction));
        $this->assertSame(1, $this->journalCount(key: 'auction_commission:'.$paymentId));
        Event::assertDispatchedTimes(AuctionCommissionSubmittedEvent::class, 1);
    }

    #[Test]
    public function a_gateway_commission_after_a_wallet_commission_is_refunded_to_the_seller_wallet(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);
        $walletPaymentId = (int) $this->commissionPayments($auction)->first()->id;

        auction_cod_commission_success($this->gatewayPaymentData(auction: $auction, payerId: $ownerParams['owner_id']));

        $refundDue = $this->refundCommissions($auction);
        $this->assertCount(1, $refundDue, 'A captured gateway commission on an already settled auction was dropped instead of recorded as owed back.');
        $this->assertSame(CommissionService::REASON_ALREADY_PAID, json_decode((string) $refundDue->first()->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
        $this->assertSame(OwnerType::SELLER, json_decode((string) $refundDue->first()->payment_info, true)[TransactionService::PAYMENT_INFO_PAYER_TYPE] ?? null);
        $this->assertCount(1, $this->commissionPayments($auction));
        $this->assertSame(1, $this->commissionTransactionCount($auction));
        $this->assertSame(1, $this->journalCount(key: 'auction_commission:'.$walletPaymentId));
        $this->assertSame([
            ['code' => LedgerAccount::PAYMENT_GATEWAY_CLEARING, 'debit' => self::COMMISSION, 'credit' => 0.0, 'party_type' => null, 'party_id' => null],
            ['code' => LedgerAccount::REFUNDS_PAYABLE, 'debit' => 0.0, 'credit' => self::COMMISSION, 'party_type' => LedgerAccount::PARTY_SELLER, 'party_id' => (string) $ownerParams['owner_id']],
        ], $this->journalLines(key: 'auction_refund_due:'.$refundDue->first()->id));
        $this->assertSame(PaymentStatus::REFUNDED, $refundDue->first()->payment_status);
        $this->assertSame(AuctionTransaction::REFUND_METHOD_WALLET, json_decode((string) $refundDue->first()->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_METHOD] ?? null);
        $this->assertSame([
            ['code' => LedgerAccount::REFUNDS_PAYABLE, 'debit' => self::COMMISSION, 'credit' => 0.0, 'party_type' => LedgerAccount::PARTY_SELLER, 'party_id' => (string) $ownerParams['owner_id']],
            ['code' => LedgerAccount::PAYABLE_TO_VENDORS, 'debit' => 0.0, 'credit' => self::COMMISSION, 'party_type' => LedgerAccount::PARTY_SELLER, 'party_id' => (string) $ownerParams['owner_id']],
        ], $this->journalLines(key: 'auction_refund_due:'.$refundDue->first()->id.':to_wallet'));
        $this->assertSellerWallet(wallet: $wallet, totalEarning: self::SELLER_EARNING, commissionGiven: self::COMMISSION);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
        Event::assertNotDispatched(AuctionCommissionPaymentVerifiedEvent::class);
    }

    #[Test]
    public function a_replayed_gateway_commission_is_applied_once_and_posted_once(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $paymentData = $this->gatewayPaymentData(auction: $auction, payerId: $ownerParams['owner_id']);

        auction_cod_commission_success($paymentData);
        auction_cod_commission_success($paymentData);

        $payments = $this->commissionPayments($auction);
        $this->assertCount(1, $payments);
        $this->assertSame(CommissionPaymentStatus::PAID, $payments->first()->payment_status);
        $this->assertSame('stripe', $payments->first()->payment_method);
        $this->assertCount(0, $this->refundCommissions($auction));
        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);
        $this->assertSellerWallet(wallet: $wallet, totalEarning: self::SELLER_EARNING, commissionGiven: 0);
        $this->assertSame(1, $this->journalCount(key: 'auction_commission:'.$payments->first()->id));
        $this->assertSame([
            ['code' => LedgerAccount::PAYMENT_GATEWAY_CLEARING, 'debit' => self::COMMISSION, 'credit' => 0.0, 'party_type' => null, 'party_id' => null],
            ['code' => LedgerAccount::AUCTION_COMMISSION_REVENUE, 'debit' => 0.0, 'credit' => self::COMMISSION, 'party_type' => null, 'party_id' => null],
        ], $this->journalLines(key: 'auction_commission:'.$payments->first()->id));
        Event::assertDispatchedTimes(AuctionCommissionPaymentVerifiedEvent::class, 1);
    }

    #[Test]
    public function a_pending_offline_commission_refuses_a_wallet_payment(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams);

        $outcome = $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);

        $this->assertSame(CommissionService::REASON_PAYMENT_IN_REVIEW, $outcome);
        $this->assertSellerWallet(wallet: $wallet, totalEarning: self::SELLER_EARNING, commissionGiven: 0);
        $this->assertFalse((bool) $auction->fresh()->admin_commission_given);
        $this->assertCount(1, $this->commissionPayments($auction));
        $this->assertSame(CommissionService::REASON_PAYMENT_IN_REVIEW, $this->commissionService()->getBlockingReason($auction->fresh()));
    }

    #[Test]
    public function a_second_offline_commission_is_refused_while_one_is_pending(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams);

        $this->assertSame(CommissionService::REASON_PAYMENT_IN_REVIEW, $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams));
        $this->assertCount(1, $this->commissionPayments($auction));
        Event::assertDispatchedTimes(AuctionCommissionSubmittedEvent::class, 1);
    }

    #[Test]
    public function a_gateway_commission_while_an_offline_commission_is_pending_is_owed_back(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams);

        auction_cod_commission_success($this->gatewayPaymentData(auction: $auction, payerId: $ownerParams['owner_id']));

        $refundDue = $this->refundCommissions($auction);
        $this->assertCount(1, $refundDue);
        $this->assertSame(CommissionService::REASON_PAYMENT_IN_REVIEW, json_decode((string) $refundDue->first()->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
        $this->assertSame(CommissionPaymentStatus::PENDING, $this->commissionPayments($auction)->first()->payment_status);
        $this->assertCount(1, $this->commissionPayments($auction));
        $this->assertFalse((bool) $auction->fresh()->admin_commission_given);
        $this->assertSame(0, $this->commissionTransactionCount($auction));
    }

    #[Test]
    public function an_offline_commission_is_not_approved_once_the_commission_was_paid(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);
        $legacyPendingId = (int) DB::table('auction_commission_payments')->insertGetId($ownerParams + [
            'auction_product_id' => $auction->id, 'amount' => self::COMMISSION, 'payment_method' => CommissionService::METHOD_OFFLINE,
            'payment_status' => CommissionPaymentStatus::PENDING, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $outcome = $this->approveOfflineCommission(paymentId: $legacyPendingId);

        $this->assertSame(CommissionService::REASON_ALREADY_PAID, $outcome);
        $this->assertSame(CommissionPaymentStatus::PENDING, DB::table('auction_commission_payments')->where('id', $legacyPendingId)->value('payment_status'));
        $this->assertSame(1, $this->commissionTransactionCount($auction));
        $this->assertSame(0, $this->journalCount(key: 'auction_commission:'.$legacyPendingId), 'Approving an offline commission on a settled auction posted a second commission journal.');
        $this->assertSame(CommissionService::OUTCOME_OK, $this->rejectOfflineCommission(paymentId: $legacyPendingId));
        $this->assertSame(CommissionPaymentStatus::REJECTED, DB::table('auction_commission_payments')->where('id', $legacyPendingId)->value('payment_status'));
    }

    #[Test]
    public function approving_rejecting_and_submitting_an_offline_commission_lock_the_auction_row_first(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();

        $submitQueries = $this->recordQueries(fn () => $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams));
        $paymentId = (int) $this->commissionPayments($auction)->first()->id;
        $approveQueries = $this->recordQueries(fn () => $this->approveOfflineCommission(paymentId: $paymentId));

        [$rejectedAuction, , $rejectedOwnerParams] = $this->deliveredCodAuction();
        $this->submitOfflineCommission(auction: $rejectedAuction, ownerParams: $rejectedOwnerParams);
        $rejectQueries = $this->recordQueries(fn () => $this->rejectOfflineCommission(paymentId: (int) $this->commissionPayments($rejectedAuction)->first()->id));

        foreach (['submit' => $submitQueries, 'approve' => $approveQueries, 'reject' => $rejectQueries] as $operation => $queries) {
            $this->assertAuctionLockedFirst(queries: $queries, message: "The offline commission {$operation} path takes a row lock before locking the auction row, the opposite order to the payment listeners.");
        }
    }

    #[Test]
    public function a_gateway_commission_locks_the_auction_row_first(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();

        $queries = $this->recordQueries(fn () => auction_cod_commission_success($this->gatewayPaymentData(auction: $auction, payerId: $ownerParams['owner_id'])));

        $this->assertAuctionLockedFirst(queries: $queries, message: 'The gateway commission path locks another row before the auction row.');
    }

    #[Test]
    public function the_backfill_posts_existing_gateway_commissions(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $paymentId = (int) DB::table('auction_commission_payments')->insertGetId($ownerParams + [
            'auction_product_id' => $auction->id, 'amount' => self::COMMISSION, 'payment_method' => 'stripe',
            'payment_status' => CommissionPaymentStatus::PAID, 'transaction_ref' => 'legacy-gateway-'.$auction->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $first = $this->backfillGatewayCommissions(afterId: $paymentId - 1);
        $second = $this->backfillGatewayCommissions(afterId: $paymentId - 1);

        $this->assertContains(AuctionLedgerBackfillListener::DOMAIN_GATEWAY_COMMISSIONS, LedgerBackfillBatchRequestedEvent::domains());
        $this->assertSame([LedgerPostingService::RESULT_POSTED], array_column($first, 'result'));
        $this->assertSame([LedgerPostingService::RESULT_ALREADY_POSTED], array_column($second, 'result'));
        $this->assertSame(1, $this->journalCount(key: 'auction_commission:'.$paymentId));
    }

    /** @return array{0: AuctionProduct, 1: SellerWallet, 2: array{owner_type: string, owner_id: int}} */
    private function deliveredCodAuction(float $sellerEarning = self::SELLER_EARNING, array $overrides = []): array
    {
        $seller = $this->seedApiSeller();

        $walletId = DB::table('seller_wallets')->insertGetId([
            'seller_id' => $seller['id'],
            'total_earning' => $sellerEarning,
            'commission_given' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $auctionId = $this->seedAuction($overrides + [
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $seller['id'],
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::DELIVERED,
            'admin_commission' => self::COMMISSION,
            'admin_commission_given' => 0,
        ])->id;

        return [
            AuctionProduct::query()->findOrFail($auctionId),
            SellerWallet::query()->findOrFail($walletId),
            ['owner_type' => OwnerType::SELLER, 'owner_id' => (int) $seller['id']],
        ];
    }

    private function assertSellerWallet(SellerWallet $wallet, float $totalEarning, float $commissionGiven): void
    {
        $stored = $wallet->fresh();

        $this->assertSame($totalEarning, (float) $stored->total_earning);
        $this->assertSame($commissionGiven, (float) $stored->commission_given);
    }

    private function commissionPayments(AuctionProduct $auction): Collection
    {
        return DB::table('auction_commission_payments')->where('auction_product_id', $auction->id)->get();
    }

    private function commissionTransactionCount(AuctionProduct $auction): int
    {
        return DB::table('auction_transactions')
            ->where(['auction_product_id' => $auction->id, 'type' => TransactionType::COMMISSION_PAYMENT, 'payment_status' => PaymentStatus::PAID])
            ->count();
    }

    /** @return list<array{sql: string, in_transaction: bool}> */
    private function recordQueries(callable $operation): array
    {
        $outerTransactionLevel = DB::transactionLevel();
        $queries = [];

        DB::listen(function (QueryExecuted $query) use ($outerTransactionLevel, &$queries): void {
            $queries[] = ['sql' => strtolower($query->sql), 'in_transaction' => $query->connection->transactionLevel() > $outerTransactionLevel];
        });

        $operation();

        return $queries;
    }

    /** @param list<array{sql: string, in_transaction: bool}> $queries */
    private function assertGuardedRowLockedBeforeFirstWrite(array $queries, array $guardedTables, string $message): void
    {
        $recorded = collect($queries);
        $firstWriteIndex = $recorded->search(fn (array $query): bool => preg_match('/^\s*(insert|update|delete)\b/', $query['sql']) === 1);
        $guardedLockIndex = $recorded->search(
            fn (array $query): bool => $query['in_transaction']
                && str_contains($query['sql'], 'for update')
                && collect($guardedTables)->contains(fn (string $table): bool => str_contains($query['sql'], "from `{$table}`")),
        );

        $this->assertNotFalse($guardedLockIndex, $message);
        $this->assertNotFalse($firstWriteIndex, 'The operation wrote nothing, so the lock order cannot be checked.');
        $this->assertLessThan($firstWriteIndex, $guardedLockIndex, $message);
    }

    private function submitOfflineCommission(AuctionProduct $auction, array $ownerParams): string
    {
        $submission = new AuctionCommissionOfflinePaymentRequestedEvent(auctionProductId: $auction->id, ownerParams: $ownerParams, amount: self::COMMISSION, paymentInfo: ['payment_note' => 'Bank slip']);

        event($submission);

        return (string) $submission->outcome;
    }

    private function approveOfflineCommission(int $paymentId): string
    {
        $approval = new AuctionCommissionOfflineApprovalRequestedEvent(commissionPaymentId: $paymentId);

        event($approval);

        return (string) $approval->outcome;
    }

    private function rejectOfflineCommission(int $paymentId): string
    {
        $rejection = new AuctionCommissionOfflineRejectionRequestedEvent(commissionPaymentId: $paymentId, rejectionNote: 'Already settled');

        event($rejection);

        return (string) $rejection->outcome;
    }

    private function gatewayPaymentData(AuctionProduct $auction, int $payerId): array
    {
        return [
            'id' => 'commission-request-'.$auction->id,
            'is_paid' => 1,
            'payer_id' => $payerId,
            'payment_method' => 'stripe',
            'payment_amount' => self::COMMISSION,
            'transaction_id' => 'commission-gateway-'.$auction->id,
            'additional_data' => json_encode(['auction_product_id' => $auction->id, 'base_amount' => self::COMMISSION, 'payer_type' => OwnerType::SELLER]),
        ];
    }

    private function refundCommissions(AuctionProduct $auction): Collection
    {
        return DB::table('auction_transactions')
            ->where(['auction_product_id' => $auction->id, 'type' => TransactionType::COMMISSION_PAYMENT])
            ->whereIn('payment_status', PaymentStatus::REFUND_STATUSES)
            ->get();
    }

    private function journalCount(string $key): int
    {
        return DB::table('ledger_journals')->where('idempotency_key', $key)->count();
    }

    private function journalLines(string $key): array
    {
        return DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->where('ledger_journals.idempotency_key', $key)
            ->orderBy('ledger_entries.line_no')
            ->get(['ledger_accounts.code', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.party_type', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => [
                'code' => (string) $line->code,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'party_type' => $line->party_type,
                'party_id' => $line->party_id === null ? null : (string) $line->party_id,
            ])
            ->all();
    }

    private function backfillGatewayCommissions(int $afterId): array
    {
        $event = new LedgerBackfillBatchRequestedEvent(domain: AuctionLedgerBackfillListener::DOMAIN_GATEWAY_COMMISSIONS, afterId: $afterId, limit: 1, origin: LedgerPostingService::ORIGIN_BACKFILL);

        event($event);

        return $event->entries;
    }

    /** @param list<array{sql: string, in_transaction: bool}> $queries */
    private function assertAuctionLockedFirst(array $queries, string $message): void
    {
        $firstLock = collect($queries)->first(fn (array $query): bool => $query['in_transaction'] && str_contains($query['sql'], 'for update'));

        $this->assertNotNull($firstLock, $message);
        $this->assertStringContainsString('from `auction_products`', $firstLock['sql'], $message);
    }

    private function payCommissionFromWallet(AuctionProduct $auction, array $ownerParams, SellerWallet $wallet): string
    {
        $payment = new AuctionCommissionWalletPaymentRequestedEvent(auctionProductId: $auction->id, ownerParams: $ownerParams, wallet: $wallet);

        event($payment);

        return (string) $payment->outcome;
    }

    private function commissionService(): CommissionService
    {
        return app(CommissionService::class);
    }
}
