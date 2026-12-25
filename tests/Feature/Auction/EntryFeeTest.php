<?php

namespace Tests\Feature\Auction;

use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Events\AuctionEntryFeeOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionEntryFeeWalletPaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Bid\BidService;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class EntryFeeTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const ENTRY_FEE_PERCENT = 10;

    private const STARTING_PRICE = 200;

    private const EXPECTED_FEE = 20.0;

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionNewParticipationEvent::class, AuctionNewBidPlacedEvent::class, AuctionPaymentRefundDueEvent::class]);
        $this->useSetting(type: 'wallet_status', value: 1);
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 1);
        $this->useSetting(type: 'auction_entry_fee_amount_value', value: self::ENTRY_FEE_PERCENT);
    }

    #[Test]
    public function the_fee_is_a_percentage_of_the_starting_price_and_free_before_the_auction_goes_live(): void
    {
        $live = $this->liveAuction();
        $upcoming = $this->liveAuction(['start_time' => now()->addHour(), 'end_time' => now()->addDay(), 'auction_current_status' => 'upcoming']);

        $this->assertSame(self::EXPECTED_FEE, $this->entryFeeService()->getPayableAmount($live));
        $this->assertSame(0.0, $this->entryFeeService()->getPayableAmount($upcoming));
    }

    #[Test]
    public function a_wallet_payment_debits_the_fee_and_joins_the_customer(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);

        $outcome = $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);

        $this->assertSame(EntryFeeService::OUTCOME_OK, $outcome);
        $this->assertSame(80.0, (float) $customer->fresh()->wallet_balance);

        $participant = DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->first();
        $this->assertSame(PaymentStatus::PAID, $participant->entry_fee_paid_status);
        $this->assertSame(PaymentStatus::VERIFIED, $participant->entry_fee_payment_status);
        $this->assertSame(self::EXPECTED_FEE, (float) $participant->entry_fee_paid_amount);
        $this->assertSame(PaymentStatus::PAID, DB::table('auction_transactions')->where('id', $participant->transaction_id)->value('payment_status'));
        $this->assertSame(1, (int) $auction->fresh()->total_participants);
    }

    #[Test]
    public function a_paid_customer_is_blocked_from_paying_the_fee_again(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);
        $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);

        $blocked = $this->entryFeeService()->getBlockingReason(auction: $auction->fresh(), customerId: (int) $customer->id, isShopClosed: false);

        $this->assertSame(EntryFeeService::REASON_ALREADY_PAID, $blocked);
        $this->assertSame(80.0, (float) $customer->fresh()->wallet_balance);
    }

    #[Test]
    public function a_repeated_wallet_payment_debits_the_fee_only_once(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);

        $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);
        $this->payFeeFromWallet(auction: $auction->fresh(), customer: $customer->fresh(), feeAmount: self::EXPECTED_FEE);

        $this->assertSame(80.0, (float) $customer->fresh()->wallet_balance, 'The second payFromWallet() debited the wallet again: the paid status is not re-checked under the lock (same race as S-43).');
    }

    #[Test]
    public function a_wallet_payment_locks_the_participation_before_the_debit(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);

        $queries = $this->recordQueries(fn () => $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE));

        $this->assertGuardedRowLockedBeforeFirstWrite(
            queries: $queries,
            guardedTables: ['auction_products', 'auction_participants'],
            message: 'payFromWallet() never reads the auction or participant row with select ... for update inside its transaction before the debit, so two concurrent payments both pass the paid-status check (same race as S-43).',
        );
    }

    #[Test]
    public function an_insufficient_wallet_balance_leaves_no_participant_and_no_debit(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 5);

        $outcome = $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);

        $this->assertSame(EntryFeeService::REASON_INSUFFICIENT_BALANCE, $outcome);
        $this->assertSame(5.0, (float) $customer->fresh()->wallet_balance);
        $this->assertFalse(DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->exists());
    }

    #[Test]
    public function a_replayed_gateway_callback_records_the_fee_once(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 0);
        $paymentData = $this->gatewayPayment(auction: $auction, customer: $customer);

        auction_entry_fee_success($paymentData);
        auction_entry_fee_success($paymentData);

        $participants = DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->get();
        $this->assertCount(1, $participants);
        $this->assertSame(PaymentStatus::PAID, $participants->first()->entry_fee_paid_status);
        $this->assertSame(1, DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE])->count());
        $this->assertSame(1, (int) $auction->fresh()->total_participants);
        Event::assertDispatchedTimes(AuctionNewParticipationEvent::class, 1);
    }

    #[Test]
    public function a_gateway_fee_from_a_customer_who_already_paid_by_wallet_is_refunded_to_the_wallet(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);

        $walletOutcome = $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);
        auction_entry_fee_success($this->gatewayPayment(auction: $auction, customer: $customer));

        $this->assertSame(EntryFeeService::OUTCOME_OK, $walletOutcome);
        $this->assertSame(100.0, (float) $customer->fresh()->wallet_balance, 'The second, gateway-paid fee was not refunded to the wallet.');

        $participant = DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->first();
        $this->assertSame(EntryFeeService::METHOD_WALLET, $participant->entry_fee_payment_method, 'The gateway payment overwrote the wallet payment already applied.');

        $transactions = DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE])->get();
        $this->assertSame([PaymentStatus::PAID, PaymentStatus::REFUNDED], $transactions->sortBy('id')->pluck('payment_status')->values()->all());
        $refundDue = $transactions->firstWhere('payment_status', PaymentStatus::REFUNDED);
        $this->assertSame('stripe', $refundDue->payment_method);
        $this->assertSame(EntryFeeService::REASON_ALREADY_PAID, json_decode((string) $refundDue->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
        $this->assertSame(AuctionTransaction::REFUND_METHOD_WALLET, json_decode((string) $refundDue->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_METHOD] ?? null);
        $this->assertSame((int) $participant->transaction_id, (int) $transactions->firstWhere('payment_status', PaymentStatus::PAID)->id);
        $this->assertSame(1, (int) $auction->fresh()->total_participants);
        Event::assertDispatchedTimes(AuctionNewParticipationEvent::class, 1);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function a_wallet_fee_after_a_gateway_fee_is_refused_without_a_debit(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);

        auction_entry_fee_success($this->gatewayPayment(auction: $auction, customer: $customer));
        $walletOutcome = $this->payFeeFromWallet(auction: $auction->fresh(), customer: $customer->fresh(), feeAmount: self::EXPECTED_FEE);

        $this->assertSame(EntryFeeService::REASON_ALREADY_PAID, $walletOutcome);
        $this->assertSame(100.0, (float) $customer->fresh()->wallet_balance);
        $this->assertSame(1, DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE])->count());
    }

    #[Test]
    public function wallet_and_gateway_fees_lock_the_auction_row_first(): void
    {
        $auction = $this->liveAuction();
        $walletCustomer = $this->customerWithWallet(balance: 100);
        $gatewayCustomer = $this->customerWithWallet(balance: 0);

        $walletQueries = $this->recordQueries(fn () => $this->payFeeFromWallet(auction: $auction, customer: $walletCustomer, feeAmount: self::EXPECTED_FEE));
        $gatewayQueries = $this->recordQueries(fn () => auction_entry_fee_success($this->gatewayPayment(auction: $auction, customer: $gatewayCustomer)));

        $this->assertFirstLockIsOnTheAuctionRow(queries: $walletQueries, message: 'The wallet entry fee locks another row before the auction row.');
        $this->assertFirstLockIsOnTheAuctionRow(queries: $gatewayQueries, message: 'The gateway entry fee locks another row before the auction row, the opposite order to the wallet payment.');
        $this->assertGuardedRowLockedBeforeFirstWrite(queries: $gatewayQueries, guardedTables: ['auction_products'], message: 'The gateway entry fee writes before it locks the auction row, so a concurrent wallet payment can pass the paid check too.');
    }

    #[Test]
    public function a_customer_who_has_not_joined_cannot_bid_while_the_fee_is_enabled(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 0);

        $outcome = app(BidService::class)->place(auction: $auction, userId: (int) $customer->id, bidAmount: self::STARTING_PRICE, isShopClosed: false);

        $this->assertSame(BidService::REASON_ENTRY_FEE_REQUIRED, $outcome['outcome']);
        $this->assertSame(0, DB::table('auction_bids')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function a_fee_turned_off_after_the_auction_was_created_lets_the_customer_join_and_bid(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 0);
        $this->useSetting(type: 'auction_entry_fee_amount_status', value: 0);

        $outcome = app(BidService::class)->place(auction: $auction, userId: (int) $customer->id, bidAmount: self::STARTING_PRICE, isShopClosed: false);

        $this->assertSame(0.0, $this->entryFeeService()->getPayableAmount($auction));
        $this->assertNotSame(BidService::REASON_ENTRY_FEE_REQUIRED, $outcome['outcome']);
        $this->assertSame(1, DB::table('auction_bids')->where('auction_product_id', $auction->id)->where('user_id', $customer->id)->count());
    }

    #[Test]
    public function a_fee_turned_on_after_the_auction_was_created_without_one_charges_nothing(): void
    {
        $auction = $this->liveAuction(['entry_fee_required' => 0]);

        $this->assertSame(0.0, $this->entryFeeService()->getPayableAmount($auction));
    }

    #[Test]
    public function a_customer_whose_offline_fee_is_still_pending_cannot_bid(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 0);
        event(new AuctionEntryFeeOfflinePaymentRequestedEvent(auctionProductId: $auction->id, customerId: (int) $customer->id, feeAmount: self::EXPECTED_FEE, paymentInfo: ['payment_note' => 'Bank slip']));

        $outcome = app(BidService::class)->place(auction: $auction->fresh(), userId: (int) $customer->id, bidAmount: self::STARTING_PRICE, isShopClosed: false);

        $this->assertSame(BidService::REASON_ENTRY_FEE_REQUIRED, $outcome['outcome'], 'A participant with an unverified offline entry fee was allowed to bid (S-20).');
    }

    #[Test]
    public function a_repeated_gateway_fee_callback_without_a_transaction_id_records_the_fee_once_and_owes_no_refund(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 0);
        $paymentData = $this->gatewayPayment(auction: $auction, customer: $customer, hasTransactionId: false);

        auction_entry_fee_success($paymentData);
        auction_entry_fee_success($paymentData);

        $transactions = DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE])->get();
        $this->assertSame([PaymentStatus::PAID], $transactions->pluck('payment_status')->all(), 'The second callback of one gateway payment became a refund-due row.');
        $this->assertSame(1, (int) $auction->fresh()->total_participants);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function a_gateway_fee_for_an_auction_that_ended_or_was_cancelled_during_checkout_is_refunded_to_the_wallet(): void
    {
        $ended = $this->liveAuction(['end_time' => now()->subMinute()]);
        $cancelled = $this->liveAuction(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED]);
        $customer = $this->customerWithWallet(balance: 0);

        auction_entry_fee_success($this->gatewayPayment(auction: $ended, customer: $customer));
        auction_entry_fee_success($this->gatewayPayment(auction: $cancelled, customer: $customer));

        foreach ([$ended, $cancelled] as $auction) {
            $transaction = DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->sole();
            $this->assertSame(PaymentStatus::REFUNDED, $transaction->payment_status, 'A fee paid for an auction that can no longer be joined was not refunded to the wallet.');
            $this->assertSame(EntryFeeService::REASON_STAGE_BLOCKED, json_decode((string) $transaction->payment_info, true)[TransactionService::PAYMENT_INFO_REFUND_REASON] ?? null);
            $this->assertFalse(DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->exists());
        }
        $this->assertSame(2 * self::EXPECTED_FEE, (float) $customer->fresh()->wallet_balance);
        Event::assertNotDispatched(AuctionPaymentRefundDueEvent::class);
    }

    #[Test]
    public function an_offline_fee_locks_the_auction_and_counts_the_participant_once(): void
    {
        $auction = $this->liveAuction(['total_participants' => 0]);
        $customer = $this->customerWithWallet(balance: 0);
        $submission = new AuctionEntryFeeOfflinePaymentRequestedEvent(auctionProductId: $auction->id, customerId: (int) $customer->id, feeAmount: self::EXPECTED_FEE, paymentInfo: ['payment_note' => 'Bank slip', 'empty' => null]);

        $queries = $this->recordQueries(fn () => event($submission));
        event($submission);

        $transaction = DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->sole();
        $this->assertSame(PaymentStatus::PENDING, $transaction->payment_status);
        $this->assertSame(['payment_note' => 'Bank slip'], json_decode((string) $transaction->payment_info, true));
        $this->assertSame((int) $transaction->id, (int) DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->value('transaction_id'));
        $this->assertSame(1, (int) $auction->fresh()->total_participants);
        $this->assertGuardedRowLockedBeforeFirstWrite(queries: $queries, guardedTables: ['auction_products'], message: 'The offline entry fee writes before it locks the auction row.');
    }

    #[Test]
    public function an_offline_fee_after_a_wallet_fee_is_refused_and_leaves_the_paid_fee_untouched(): void
    {
        $auction = $this->liveAuction(['total_participants' => 0]);
        $customer = $this->customerWithWallet(balance: 100);

        $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);
        $outcome = $this->submitOfflineFee(auction: $auction, customer: $customer);

        $this->assertSame(EntryFeeService::REASON_ALREADY_PAID, $outcome, 'An offline fee was accepted after the wallet fee was paid.');
        $this->assertPaidFeeUntouched(auction: $auction, customer: $customer, paymentMethod: EntryFeeService::METHOD_WALLET);
        $this->assertSame(80.0, (float) $customer->fresh()->wallet_balance);
    }

    #[Test]
    public function an_offline_fee_after_a_gateway_fee_is_refused_and_leaves_the_paid_fee_untouched(): void
    {
        $auction = $this->liveAuction(['total_participants' => 0]);
        $customer = $this->customerWithWallet(balance: 0);

        auction_entry_fee_success($this->gatewayPayment(auction: $auction, customer: $customer));
        $outcome = $this->submitOfflineFee(auction: $auction, customer: $customer);

        $this->assertSame(EntryFeeService::REASON_ALREADY_PAID, $outcome, 'An offline fee was accepted after the gateway fee was paid.');
        $this->assertPaidFeeUntouched(auction: $auction, customer: $customer, paymentMethod: 'stripe');
    }

    #[Test]
    public function an_offline_fee_for_an_auction_that_can_no_longer_be_joined_is_refused(): void
    {
        $auction = $this->liveAuction(['is_canceled' => 1, 'auction_current_status' => AuctionStatus::CANCELED]);
        $customer = $this->customerWithWallet(balance: 0);

        $outcome = $this->submitOfflineFee(auction: $auction, customer: $customer);

        $this->assertSame(EntryFeeService::REASON_STAGE_BLOCKED, $outcome);
        $this->assertFalse(DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->exists());
        $this->assertFalse(DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->exists());
    }

    #[Test]
    public function recording_an_entry_fee_never_downgrades_a_paid_fee(): void
    {
        $auction = $this->liveAuction();
        $customer = $this->customerWithWallet(balance: 100);
        $this->payFeeFromWallet(auction: $auction, customer: $customer, feeAmount: self::EXPECTED_FEE);

        app(TransactionService::class)->recordEntryFee(
            auctionProductId: $auction->id,
            customerId: (int) $customer->id,
            amount: self::EXPECTED_FEE,
            paymentMethod: EntryFeeService::METHOD_OFFLINE,
            paymentStatus: PaymentStatus::PENDING,
            paymentInfo: ['payment_note' => 'Bank slip'],
        );

        $transaction = DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE])->sole();
        $this->assertSame(PaymentStatus::PAID, $transaction->payment_status, 'recordEntryFee() turned a paid entry fee back into a pending one.');
        $this->assertSame(EntryFeeService::METHOD_WALLET, $transaction->payment_method);
    }

    #[Test]
    public function joining_twice_counts_the_participant_once(): void
    {
        $auction = $this->liveAuction(['start_time' => now()->addHour(), 'end_time' => now()->addDay(), 'auction_current_status' => 'upcoming']);
        $customer = $this->customerWithWallet(balance: 0);

        $this->entryFeeService()->join($auction, (int) $customer->id);
        $this->entryFeeService()->join($auction->fresh(), (int) $customer->id);

        $this->assertSame(1, (int) $auction->fresh()->total_participants);
        $this->assertSame(1, DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->count());
        Event::assertDispatchedTimes(AuctionNewParticipationEvent::class, 1);
    }

    #[Test]
    public function a_join_racing_another_join_for_the_same_customer_neither_counts_nor_announces_a_second_participant(): void
    {
        $auction = $this->liveAuction(['start_time' => now()->addHour(), 'end_time' => now()->addDay(), 'auction_current_status' => 'upcoming']);
        $customer = $this->customerWithWallet(balance: 0);
        $participantsBefore = (int) $auction->total_participants;
        $hasRacingJoinLanded = false;

        DB::listen(function (QueryExecuted $query) use ($auction, $customer, &$hasRacingJoinLanded): void {
            $isParticipantRead = str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '`auction_participants`');

            if ($hasRacingJoinLanded || ! $isParticipantRead) {
                return;
            }

            $hasRacingJoinLanded = true;
            DB::table('auction_participants')->insert([
                'auction_product_id' => $auction->id,
                'user_id' => $customer->id,
                'entry_fee_paid_status' => PaymentStatus::UNPAID,
                'entry_fee_payment_status' => PaymentStatus::PENDING,
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->assertSame(EntryFeeService::OUTCOME_JOINED, $this->entryFeeService()->join($auction, (int) $customer->id));

        $this->assertTrue($hasRacingJoinLanded);
        $this->assertSame($participantsBefore, (int) $auction->fresh()->total_participants);
        $this->assertSame(1, DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->count());
        Event::assertNotDispatched(AuctionNewParticipationEvent::class);
    }

    private function submitOfflineFee(AuctionProduct $auction, User $customer): string
    {
        $submission = new AuctionEntryFeeOfflinePaymentRequestedEvent(auctionProductId: $auction->id, customerId: (int) $customer->id, feeAmount: self::EXPECTED_FEE, paymentInfo: ['payment_note' => 'Bank slip']);

        event($submission);

        return (string) $submission->outcome;
    }

    private function assertPaidFeeUntouched(AuctionProduct $auction, User $customer, string $paymentMethod): void
    {
        $transaction = DB::table('auction_transactions')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id, 'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE])->sole();
        $this->assertSame(PaymentStatus::PAID, $transaction->payment_status, 'The offline submission overwrote the paid entry fee row.');
        $this->assertSame($paymentMethod, $transaction->payment_method);

        $participant = DB::table('auction_participants')->where(['auction_product_id' => $auction->id, 'user_id' => $customer->id])->sole();
        $this->assertSame(PaymentStatus::PAID, $participant->entry_fee_paid_status, 'The offline submission made a paid participant unpaid.');
        $this->assertSame(PaymentStatus::VERIFIED, $participant->entry_fee_payment_status);
        $this->assertSame($paymentMethod, $participant->entry_fee_payment_method);
        $this->assertSame((int) $transaction->id, (int) $participant->transaction_id);
        $this->assertSame(1, (int) $auction->fresh()->total_participants);
    }

    private function payFeeFromWallet(AuctionProduct $auction, User $customer, float $feeAmount): string
    {
        $payment = new AuctionEntryFeeWalletPaymentRequestedEvent(auctionProductId: $auction->id, customer: $customer, feeAmount: $feeAmount);

        event($payment);

        return (string) $payment->outcome;
    }

    private function liveAuction(array $overrides = []): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction($overrides + ['starting_price' => self::STARTING_PRICE, 'entry_fee_required' => 1])->id);
    }

    private function customerWithWallet(float $balance): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Entry Fee Customer',
            'f_name' => 'Entry',
            'l_name' => 'Fee',
            'email' => "auction.entry.fee.{$batch}@example.test",
            'phone' => '+1700100'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'wallet_balance' => $balance,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    /** @return array<string, mixed> */
    private function gatewayPayment(AuctionProduct $auction, User $customer, bool $hasTransactionId = true): array
    {
        return [
            'id' => 'entry-fee-request-'.$auction->id.'-'.$customer->id,
            'is_paid' => 1,
            'payer_id' => $customer->id,
            'payment_method' => 'stripe',
            'payment_amount' => self::EXPECTED_FEE,
            'transaction_id' => $hasTransactionId ? 'entry-fee-gateway-'.$auction->id : null,
            'additional_data' => json_encode(['auction_product_id' => $auction->id, 'base_amount' => self::EXPECTED_FEE]),
        ];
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

    private function assertFirstLockIsOnTheAuctionRow(array $queries, string $message): void
    {
        $firstLock = collect($queries)->first(fn (array $query): bool => str_contains($query['sql'], 'for update'));

        $this->assertNotNull($firstLock, $message);
        $this->assertStringContainsString('from `auction_products`', $firstLock['sql'], $message);
    }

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

    private function entryFeeService(): EntryFeeService
    {
        return app(EntryFeeService::class);
    }

    private function useSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => is_array($value) ? json_encode($value) : $value]);
        AppCache::forgetAll();
        RequestMemo::flush();
    }
}
