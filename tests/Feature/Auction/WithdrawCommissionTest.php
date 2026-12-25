<?php

namespace Tests\Feature\Auction;

use App\Enums\LedgerAccount;
use App\Models\Admin;
use App\Models\SellerWallet;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Events\AuctionCommissionOfflineApprovalRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionCommissionSubmittedEvent;
use Modules\Auction\app\Events\AuctionCommissionWalletPaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Events\AuctionWithdrawalStatusChangedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class WithdrawCommissionTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const COMMISSION = 25.0;

    private const SALE_TOTAL = 100.0;

    private const SELLER_EARNING = 100.0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            AuctionCommissionPaymentVerifiedEvent::class,
            AuctionCommissionSubmittedEvent::class,
            AuctionPaymentRefundDueEvent::class,
            AuctionWithdrawalStatusChangedEvent::class,
        ]);
    }

    #[Test]
    public function approving_a_withdraw_that_withholds_the_commission_records_a_payout_deduction_booked_against_the_owner_payable(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $withdrawId = $this->pendingWithdraw(auction: $auction, ownerParams: $ownerParams, commission: self::COMMISSION);

        $this->approveWithdraw(withdrawId: $withdrawId, payoutMethod: 'cash')->assertRedirect();

        $payments = $this->commissionPayments($auction);
        $this->assertCount(1, $payments);
        $this->assertSame(CommissionService::METHOD_PAYOUT_DEDUCTION, $payments->first()->payment_method);
        $this->assertSame('cash', json_decode((string) $payments->first()->payment_info, true)['payout_method'] ?? null);
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, self::COMMISSION, 0.0, LedgerAccount::PARTY_SELLER, (string) $ownerParams['owner_id']],
            [LedgerAccount::AUCTION_COMMISSION_REVENUE, 0.0, self::COMMISSION, null, null],
        ], $this->journalLines(key: 'auction_commission:'.$payments->first()->id));
        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);
        $this->assertSame(self::SALE_TOTAL - self::COMMISSION, $this->payoutAmount(auction: $auction));
        $this->assertSame(1, $this->commissionTransactionCount(auction: $auction));
    }

    #[Test]
    public function the_gateway_commission_backfill_skips_payout_deductions_and_legacy_payout_methods(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $deductionIds = array_map(
            fn (string $method): int => $this->insertPaidCommission(auction: $auction, ownerParams: $ownerParams, method: $method),
            [CommissionService::METHOD_PAYOUT_DEDUCTION, 'cash', 'auction_wallet', 'others'],
        );
        $gatewayId = $this->insertPaidCommission(auction: $auction, ownerParams: $ownerParams, method: 'stripe');

        $backfilled = $this->commissionService()->getGatewayPaymentsForLedgerBackfill(afterId: $deductionIds[0] - 1, limit: 50)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertSame([$gatewayId], array_values(array_intersect($backfilled, [...$deductionIds, $gatewayId])));

        foreach ([CommissionService::METHOD_PAYOUT_DEDUCTION, 'cash', 'auction_wallet', 'others', CommissionService::METHOD_WALLET, CommissionService::METHOD_OFFLINE] as $method) {
            $this->assertFalse($this->commissionService()->isGatewayPayment(paymentMethod: $method), "{$method} is treated as gateway cash.");
        }

        $this->assertTrue($this->commissionService()->isGatewayPayment(paymentMethod: 'stripe'));
    }

    #[Test]
    public function a_withdraw_that_withholds_the_commission_refuses_a_wallet_commission(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $this->pendingWithdraw(auction: $auction, ownerParams: $ownerParams, commission: self::COMMISSION);

        $outcome = $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet);

        $this->assertSame(CommissionService::REASON_WITHHELD_BY_WITHDRAW, $outcome);
        $this->assertSame(self::SELLER_EARNING, (float) $wallet->fresh()->total_earning);
        $this->assertCount(0, $this->commissionPayments($auction));
        $this->assertFalse((bool) $auction->fresh()->admin_commission_given);
    }

    #[Test]
    public function a_gateway_commission_while_a_withdraw_withholds_it_is_refunded_to_the_seller_wallet(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $this->pendingWithdraw(auction: $auction, ownerParams: $ownerParams, commission: self::COMMISSION);

        auction_cod_commission_success($this->gatewayPaymentData(auction: $auction, payerId: $ownerParams['owner_id']));

        $refundDue = $this->refundDueCommissions($auction);
        $this->assertCount(1, $refundDue);
        $this->assertSame(CommissionService::REASON_WITHHELD_BY_WITHDRAW, json_decode((string) $refundDue->first()->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
        $this->assertSame(PaymentStatus::REFUNDED, $refundDue->first()->payment_status);
        $this->assertSame(self::SELLER_EARNING + self::COMMISSION, (float) $wallet->fresh()->total_earning);
        $this->assertCount(0, $this->commissionPayments($auction));
        $this->assertFalse((bool) $auction->fresh()->admin_commission_given);
    }

    #[Test]
    public function an_offline_commission_is_neither_submitted_nor_approved_while_a_withdraw_withholds_it(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $this->assertSame(CommissionService::OUTCOME_OK, $this->submitOfflineCommission(auction: $auction, ownerParams: $ownerParams));
        $paymentId = (int) $this->commissionPayments($auction)->first()->id;
        $this->pendingWithdraw(auction: $auction, ownerParams: $ownerParams, commission: self::COMMISSION);

        [$secondAuction, , $secondOwnerParams] = $this->deliveredCodAuction();
        $this->pendingWithdraw(auction: $secondAuction, ownerParams: $secondOwnerParams, commission: self::COMMISSION);

        $this->assertSame(CommissionService::REASON_WITHHELD_BY_WITHDRAW, $this->approveOfflineCommission(paymentId: $paymentId));
        $this->assertSame(CommissionPaymentStatus::PENDING, $this->commissionPayments($auction)->first()->payment_status);
        $this->assertSame(CommissionService::REASON_WITHHELD_BY_WITHDRAW, $this->submitOfflineCommission(auction: $secondAuction, ownerParams: $secondOwnerParams));
        $this->assertCount(0, $this->commissionPayments($secondAuction));
    }

    #[Test]
    public function approving_a_withdraw_after_the_commission_was_paid_elsewhere_pays_the_full_amount_and_takes_no_second_commission(): void
    {
        [$auction, $wallet, $ownerParams] = $this->deliveredCodAuction();
        $withdrawId = $this->pendingWithdraw(auction: $auction, ownerParams: $ownerParams, commission: self::COMMISSION);
        DB::table('auction_withdraws')->where('id', $withdrawId)->update(['status' => WithdrawStatus::DENIED_STATUS]);
        $this->assertSame(CommissionService::OUTCOME_OK, $this->payCommissionFromWallet(auction: $auction, ownerParams: $ownerParams, wallet: $wallet));
        DB::table('auction_withdraws')->where('id', $withdrawId)->update(['status' => WithdrawStatus::PENDING]);

        $this->approveWithdraw(withdrawId: $withdrawId, payoutMethod: 'others')->assertRedirect();

        $this->assertSame(self::SALE_TOTAL, $this->payoutAmount(auction: $auction));
        $withdraw = DB::table('auction_withdraws')->find($withdrawId);
        $this->assertSame(WithdrawStatus::APPROVED, $withdraw->status);
        $this->assertSame(self::SALE_TOTAL, (float) $withdraw->amount);
        $this->assertSame(0.0, (float) $withdraw->commission_amount);
        $this->assertCount(1, $this->commissionPayments($auction));
        $this->assertSame(CommissionService::METHOD_WALLET, $this->commissionPayments($auction)->first()->payment_method);
        $this->assertSame(1, $this->commissionTransactionCount(auction: $auction));
        $this->assertSame(self::SELLER_EARNING - self::COMMISSION, (float) $wallet->fresh()->total_earning);
    }

    #[Test]
    public function a_withdraw_is_approved_once_and_its_auction_row_is_locked_first(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $withdrawId = $this->pendingWithdraw(auction: $auction, ownerParams: $ownerParams, commission: self::COMMISSION);

        $queries = $this->recordQueries(fn () => $this->approveWithdraw(withdrawId: $withdrawId, payoutMethod: 'cash'));
        $this->approveWithdraw(withdrawId: $withdrawId, payoutMethod: 'cash');

        $firstLock = collect($queries)->first(fn (array $query): bool => $query['in_transaction'] && str_contains($query['sql'], 'for update'));
        $this->assertNotNull($firstLock, 'The withdraw approval takes no row lock.');
        $this->assertStringContainsString('from `auction_products`', $firstLock['sql'], 'The withdraw approval locks another row before the auction row.');
        $this->assertSame(1, DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'type' => TransactionType::WITHDRAW_PAYOUT])->count());
        $this->assertCount(1, $this->commissionPayments($auction));
    }

    #[Test]
    public function a_failed_gateway_commission_attempt_does_not_swallow_a_later_success_with_the_same_transaction_id(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $paymentData = $this->gatewayPaymentData(auction: $auction, payerId: $ownerParams['owner_id']);

        auction_cod_commission_fail(['is_paid' => 0] + $paymentData);
        auction_cod_commission_success($paymentData);

        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);
        $this->assertCount(1, $this->commissionPayments($auction));
        $this->assertSame(1, $this->commissionTransactionCount(auction: $auction));
        Event::assertDispatchedTimes(AuctionCommissionPaymentVerifiedEvent::class, 1);
    }

    #[Test]
    public function only_a_settled_or_refund_row_counts_as_a_recorded_gateway_payment(): void
    {
        [$auction, , $ownerParams] = $this->deliveredCodAuction();
        $transactionId = DB::table('auction_transactions')->insertGetId([
            'auction_product_id' => $auction->id, 'user_id' => $ownerParams['owner_id'], 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE,
            'amount' => 10, 'payment_method' => 'stripe', 'payment_status' => PaymentStatus::DENIED, 'transaction_ref' => 'entry-ref-'.$auction->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $isRecorded = fn (): bool => app(TransactionService::class)->hasRecordedPayment(
            auctionProductId: $auction->id,
            customerId: $ownerParams['owner_id'],
            type: EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE,
            paymentRequestId: null,
            transactionRef: 'entry-ref-'.$auction->id,
        );

        $this->assertFalse($isRecorded());

        foreach ([PaymentStatus::PAID, PaymentStatus::COMPLETED, PaymentStatus::REFUND_DUE, PaymentStatus::REFUNDED] as $status) {
            DB::table('auction_transactions')->where('id', $transactionId)->update(['payment_status' => $status]);
            $this->assertTrue($isRecorded(), "A {$status} row is not treated as a recorded payment.");
        }
    }

    /** @return array{0: AuctionProduct, 1: SellerWallet, 2: array{owner_type: string, owner_id: int}} */
    private function deliveredCodAuction(): array
    {
        $seller = $this->seedApiSeller();

        $walletId = DB::table('seller_wallets')->insertGetId([
            'seller_id' => $seller['id'],
            'total_earning' => self::SELLER_EARNING,
            'commission_given' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $auctionId = $this->seedAuction([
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

    private function pendingWithdraw(AuctionProduct $auction, array $ownerParams, float $commission): int
    {
        return DB::table('auction_withdraws')->insertGetId($ownerParams + [
            'auction_product_id' => $auction->id,
            'amount' => self::SALE_TOTAL - $commission,
            'commission_amount' => $commission,
            'request_time' => now(),
            'status' => WithdrawStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function approveWithdraw(int $withdrawId, string $payoutMethod): mixed
    {
        return $this->actingAs($this->superAdmin(), 'admin')->post(
            route('admin.people.vendors.withdraw-list.auction.status', $withdrawId),
            ['status' => WithdrawStatus::APPROVED, 'payment_method' => $payoutMethod, 'payment_info' => 'Payout ref '.$withdrawId],
        );
    }

    private function insertPaidCommission(AuctionProduct $auction, array $ownerParams, string $method): int
    {
        return (int) DB::table('auction_commission_payments')->insertGetId($ownerParams + [
            'auction_product_id' => $auction->id, 'amount' => self::COMMISSION, 'payment_method' => $method,
            'payment_status' => CommissionPaymentStatus::PAID, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function payoutAmount(AuctionProduct $auction): float
    {
        return (float) DB::table('auction_transactions')
            ->where(['auction_product_id' => $auction->id, 'type' => TransactionType::WITHDRAW_PAYOUT])
            ->value('amount');
    }

    private function commissionPayments(AuctionProduct $auction): Collection
    {
        return DB::table('auction_commission_payments')->where('auction_product_id', $auction->id)->get();
    }

    private function commissionTransactionCount(AuctionProduct $auction): int
    {
        return DB::table('auction_transactions')
            ->where(['auction_product_id' => $auction->id, 'type' => TransactionType::COMMISSION_PAYMENT])
            ->whereIn('payment_status', PaymentStatus::VALID)
            ->count();
    }

    private function refundDueCommissions(AuctionProduct $auction): Collection
    {
        return DB::table('auction_transactions')
            ->where(['auction_product_id' => $auction->id, 'type' => TransactionType::COMMISSION_PAYMENT])
            ->whereIn('payment_status', PaymentStatus::REFUND_STATUSES)
            ->get();
    }

    private function journalLines(string $key): array
    {
        return DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.idempotency_key', $key)
            ->orderBy('ledger_entries.line_no')
            ->get(['ledger_accounts.code', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.party_type', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => [$line->code, (float) $line->debit, (float) $line->credit, $line->party_type, $line->party_id])
            ->all();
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

    private function gatewayPaymentData(AuctionProduct $auction, int $payerId): array
    {
        return [
            'id' => 'withdraw-commission-request-'.$auction->id,
            'is_paid' => 1,
            'payer_id' => $payerId,
            'payment_method' => 'stripe',
            'payment_amount' => self::COMMISSION,
            'transaction_id' => 'withdraw-commission-gateway-'.$auction->id,
            'additional_data' => json_encode(['auction_product_id' => $auction->id, 'base_amount' => self::COMMISSION, 'payer_type' => OwnerType::SELLER]),
        ];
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

    private function payCommissionFromWallet(AuctionProduct $auction, array $ownerParams, SellerWallet $wallet): string
    {
        $payment = new AuctionCommissionWalletPaymentRequestedEvent(auctionProductId: $auction->id, ownerParams: $ownerParams, wallet: $wallet);

        event($payment);

        return (string) $payment->outcome;
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Withdraw Admin', 'email' => 'withdraw.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function commissionService(): CommissionService
    {
        return app(CommissionService::class);
    }
}
