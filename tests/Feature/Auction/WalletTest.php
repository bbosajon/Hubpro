<?php

namespace Tests\Feature\Auction;

use App\Enums\LedgerAccount;
use App\Models\Admin;
use App\Models\User;
use App\Models\WithdrawalMethod;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Passport;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WalletTransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionCommissionDueBalancePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Events\AuctionWalletAdjustmentRequestedEvent;
use Modules\Auction\app\Events\AuctionWalletWithdrawRequestedEvent;
use Modules\Auction\app\Events\AuctionWalletWithdrawStatusChangedEvent;
use Modules\Auction\app\Events\AuctionWalletWithdrawSubmittedEvent;
use Modules\Auction\app\Events\AuctionWithdrawalStatusChangedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\Wallet\WalletService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class WalletTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use PinsBusinessSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const GATEWAY_METHOD = 'stripe';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([
            AuctionClaimPaymentVerifiedEvent::class,
            AuctionDeliveryStatusChangedEvent::class,
            AuctionWalletWithdrawSubmittedEvent::class,
            AuctionWalletWithdrawStatusChangedEvent::class,
            AuctionWithdrawalStatusChangedEvent::class,
        ]);
    }

    #[Test]
    public function delivering_a_platform_paid_auction_credits_bid_shipping_and_tax_to_the_auction_balance_once(): void
    {
        $sellerId = $this->seller();
        $auction = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 100, shipping: 20, tax: 10, commission: 13, method: self::GATEWAY_METHOD);

        $this->deliver(auction: $auction);
        $this->deliver(auction: $auction);

        $this->assertSame(130.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
        $this->assertSame(130.0, $this->wallet(OwnerType::SELLER, $sellerId)['total_earning']);
        $this->assertSame(1, DB::table('auction_wallet_transactions')->where(['auction_product_id' => $auction->id, 'type' => WalletTransactionType::DELIVERY_CREDIT])->count());
        $this->assertSame(['total' => 13.0, 'paid' => 0.0, 'due' => 13.0], $this->commission(OwnerType::SELLER, $sellerId));
    }

    #[Test]
    public function an_auction_that_ended_before_the_wallet_start_is_neither_credited_nor_counted_as_due(): void
    {
        $sellerId = $this->seller();
        $auction = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 100, shipping: 20, tax: 10, commission: 13, method: self::GATEWAY_METHOD);

        try {
            $this->pinBusinessSetting(type: ProductService::WALLET_STARTED_AT_SETTING, value: now()->subDay()->toDateTimeString());

            $this->deliver(auction: $auction);

            $this->assertSame(0.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
            $this->assertSame(0, DB::table('auction_wallet_transactions')->where('auction_product_id', $auction->id)->count());
            $this->assertSame(['total' => 0.0, 'paid' => 0.0, 'due' => 0.0], $this->commission(OwnerType::SELLER, $sellerId));
        } finally {
            $this->forgetWalletStart();
        }
    }

    #[Test]
    public function an_auction_that_ends_after_the_wallet_start_is_credited_and_its_commission_is_due(): void
    {
        $sellerId = $this->seller();
        $auction = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 100, shipping: 20, tax: 10, commission: 13, method: self::GATEWAY_METHOD);

        try {
            $this->pinBusinessSetting(type: ProductService::WALLET_STARTED_AT_SETTING, value: now()->subDays(5)->toDateTimeString());

            $this->deliver(auction: $auction);

            $this->assertSame(130.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
            $this->assertSame(['total' => 13.0, 'paid' => 0.0, 'due' => 13.0], $this->commission(OwnerType::SELLER, $sellerId));
        } finally {
            $this->forgetWalletStart();
        }
    }

    #[Test]
    public function delivering_a_cash_on_delivery_auction_credits_nothing_and_makes_its_commission_due(): void
    {
        $customerId = $this->customer()->id;
        $auction = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 1000, shipping: 0, tax: 0, commission: 100, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);

        $this->deliver(auction: $auction);

        $this->assertSame(0.0, $this->wallet(OwnerType::CUSTOMER, $customerId)['auction_balance']);
        $this->assertSame(['total' => 100.0, 'paid' => 0.0, 'due' => 100.0], $this->commission(OwnerType::CUSTOMER, $customerId));
        $this->assertSame(WalletService::REASON_NOTHING_TO_ADJUST, $this->adjust(OwnerType::CUSTOMER, $customerId)->outcome);
    }

    #[Test]
    public function a_vendor_adjustment_takes_the_commission_and_moves_the_rest_into_the_seller_wallet_with_journals(): void
    {
        $sellerId = $this->seller();
        DB::table('seller_wallets')->insert(['seller_id' => $sellerId, 'total_earning' => 50, 'commission_given' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $auction = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 1000, shipping: 0, tax: 0, commission: 100, method: self::GATEWAY_METHOD);
        $this->deliver(auction: $auction);

        $adjustment = $this->adjust(OwnerType::SELLER, $sellerId);

        $this->assertSame(WalletService::OUTCOME_OK, $adjustment->outcome);
        $this->assertSame(100.0, $adjustment->commissionDeducted);
        $this->assertSame(900.0, $adjustment->movedToWithdrawable);
        $this->assertSame(0.0, $adjustment->remainingDue);
        $this->assertSame(0.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
        $this->assertSame(950.0, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('total_earning'));
        $this->assertTrue((bool) $auction->fresh()->admin_commission_given);

        $payment = DB::table('auction_commission_payments')->where('auction_product_id', $auction->id)->first();
        $this->assertSame(CommissionService::METHOD_WALLET_ADJUSTMENT, $payment->payment_method);
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 100.0, 0.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
            [LedgerAccount::AUCTION_COMMISSION_REVENUE, 0.0, 100.0, null, null],
        ], $this->journalLines(key: 'auction_commission:'.$payment->id));

        $move = DB::table('auction_wallet_transactions')->where(['owner_id' => $sellerId, 'type' => WalletTransactionType::MOVED_TO_SELLER_WALLET])->first();
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 900.0, 0.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
            [LedgerAccount::PAYABLE_TO_VENDORS, 0.0, 900.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'auction_wallet_move:'.$move->id));
    }

    #[Test]
    public function a_digital_and_a_cash_on_delivery_sale_settle_both_commissions_from_the_digital_balance(): void
    {
        $customerId = $this->customer()->id;
        $digital = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 300, shipping: 0, tax: 0, commission: 30, method: self::GATEWAY_METHOD);
        $cod = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 1000, shipping: 0, tax: 0, commission: 100, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);
        $this->deliver(auction: $digital);
        $this->deliver(auction: $cod);

        $adjustment = $this->adjust(OwnerType::CUSTOMER, $customerId);

        $this->assertSame(130.0, $adjustment->commissionDeducted);
        $this->assertSame(170.0, $adjustment->movedToWithdrawable);
        $this->assertSame(['auction_balance' => 0.0, 'withdrawable_balance' => 170.0], array_intersect_key($this->wallet(OwnerType::CUSTOMER, $customerId), array_flip(['auction_balance', 'withdrawable_balance'])));
        $this->assertSame(['total' => 130.0, 'paid' => 130.0, 'due' => 0.0], $this->commission(OwnerType::CUSTOMER, $customerId));
    }

    #[Test]
    public function a_balance_smaller_than_the_due_pays_only_part_of_it_and_leaves_the_rest_due(): void
    {
        $customerId = $this->customer()->id;
        $digital = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 50, shipping: 0, tax: 0, commission: 5, method: self::GATEWAY_METHOD);
        $cod = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 1000, shipping: 0, tax: 0, commission: 100, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);
        $this->deliver(auction: $digital);
        $this->deliver(auction: $cod);

        $adjustment = $this->adjust(OwnerType::CUSTOMER, $customerId);

        $this->assertSame(50.0, $adjustment->commissionDeducted);
        $this->assertSame(0.0, $adjustment->movedToWithdrawable);
        $this->assertSame(55.0, $adjustment->remainingDue);
        $this->assertTrue((bool) $digital->fresh()->admin_commission_given);
        $this->assertSame(45.0, (float) $cod->fresh()->admin_commission_paid);
        $this->assertFalse((bool) $cod->fresh()->admin_commission_given);
    }

    public static function storefrontThemes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    #[DataProvider('storefrontThemes')]
    public function a_digitally_paid_delivered_auction_with_commission_due_offers_the_wallet_adjustment_first(string $theme): void
    {
        config(['app.theme' => $theme]);
        $customer = $this->customer();
        $auction = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: (int) $customer->id, bid: 100, shipping: 20, tax: 10, commission: 13, method: self::GATEWAY_METHOD);
        $this->deliver(auction: $auction);
        $this->applyHttpViewSettings();

        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('auction.wallet.index'))
            ->assertOk()
            ->assertSee('data-bs-target="#auction-wallet-adjustment-modal"', false)
            ->assertDontSee('data-bs-target="#auction-wallet-pay-due-modal"', false)
            ->assertSee(webCurrencyConverter(amount: 117), false)
            ->assertSee('Amount after Wallet Adjustment. Complete Wallet Adjustment to withdraw it.', false);

        Passport::actingAs($customer, [], 'api');
        $wallet = $this->getJson('api/v6/auction/wallet');
        $wallet->assertOk();
        $this->assertSame('adjust', $wallet->json('content.data.current_step'));
        $this->assertTrue($wallet->json('content.data.can_adjust'));
        $this->assertEquals(0, $wallet->json('content.data.withdrawable_balance'));
        $this->assertEquals(117, $wallet->json('content.data.withdrawable_balance_after_adjustment'));

        $this->postJson('api/v6/auction/wallet/adjust')->assertOk();

        $this->assertSame(['auction_balance' => 0.0, 'withdrawable_balance' => 117.0], $this->balances(OwnerType::CUSTOMER, (int) $customer->id));
        $settled = $this->getJson('api/v6/auction/wallet');
        $this->assertSame('withdraw', $settled->json('content.data.current_step'));
        $this->assertNull($settled->json('content.data.withdrawable_balance_after_adjustment'));
        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('auction.wallet.index'))
            ->assertOk()
            ->assertDontSee('Amount after Wallet Adjustment', false);
    }

    #[Test]
    public function with_nothing_due_delivery_moves_the_whole_balance_to_withdrawable_without_an_adjustment(): void
    {
        $customerId = $this->customer()->id;
        $auction = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 400, shipping: 0, tax: 0, commission: 0, method: self::GATEWAY_METHOD);
        $this->deliver(auction: $auction);

        $this->assertSame(['auction_balance' => 0.0, 'withdrawable_balance' => 400.0], $this->balances(OwnerType::CUSTOMER, $customerId));
        $this->assertSame(1, DB::table('auction_wallet_transactions')->where(['owner_id' => $customerId, 'type' => WalletTransactionType::MOVED_TO_WITHDRAWABLE])->count());
        $this->assertSame(WalletService::REASON_NOTHING_TO_ADJUST, $this->adjust(OwnerType::CUSTOMER, $customerId)->outcome);
    }

    #[Test]
    public function with_nothing_due_a_vendor_delivery_moves_the_balance_into_the_seller_wallet_without_an_adjustment(): void
    {
        $sellerId = $this->seller();
        DB::table('seller_wallets')->insert(['seller_id' => $sellerId, 'total_earning' => 50, 'commission_given' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $auction = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 300, shipping: 0, tax: 0, commission: 0, method: self::GATEWAY_METHOD);
        $this->deliver(auction: $auction);

        $this->assertSame(0.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
        $this->assertSame(350.0, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('total_earning'));
        $this->assertSame(1, DB::table('auction_wallet_transactions')->where(['owner_id' => $sellerId, 'type' => WalletTransactionType::MOVED_TO_SELLER_WALLET])->count());
    }

    #[Test]
    public function paying_the_whole_due_moves_the_auction_balance_to_withdrawable_without_an_adjustment(): void
    {
        $customerId = $this->customer()->id;
        $digital = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 300, shipping: 0, tax: 0, commission: 30, method: self::GATEWAY_METHOD);
        $cod = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 1000, shipping: 0, tax: 0, commission: 100, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);
        $this->deliver(auction: $digital);
        $this->deliver(auction: $cod);

        $this->assertSame(['auction_balance' => 300.0, 'withdrawable_balance' => 0.0], $this->balances(OwnerType::CUSTOMER, $customerId));

        auction_commission_due_success($this->duePaymentData(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, amount: 100, requestId: 'due-part'));

        $this->assertSame(['auction_balance' => 300.0, 'withdrawable_balance' => 0.0], $this->balances(OwnerType::CUSTOMER, $customerId));

        auction_commission_due_success($this->duePaymentData(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, amount: 30, requestId: 'due-rest'));

        $this->assertSame(0.0, $this->commission(OwnerType::CUSTOMER, $customerId)['due']);
        $this->assertSame(['auction_balance' => 0.0, 'withdrawable_balance' => 300.0], $this->balances(OwnerType::CUSTOMER, $customerId));
        $this->assertSame(WalletService::REASON_NOTHING_TO_ADJUST, $this->adjust(OwnerType::CUSTOMER, $customerId)->outcome);
    }

    #[Test]
    public function a_vendor_paying_the_whole_due_from_the_seller_wallet_gets_the_auction_balance_moved_without_an_adjustment(): void
    {
        $sellerId = $this->seller();
        DB::table('seller_wallets')->insert(['seller_id' => $sellerId, 'total_earning' => 200, 'commission_given' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $digital = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 100, shipping: 0, tax: 0, commission: 10, method: self::GATEWAY_METHOD);
        $cod = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 500, shipping: 0, tax: 0, commission: 50, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);
        $this->deliver(auction: $digital);
        $this->deliver(auction: $cod);

        $payment = new AuctionCommissionDueBalancePaymentRequestedEvent(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        event($payment);

        $this->assertSame(WalletService::OUTCOME_OK, $payment->outcome);
        $this->assertSame(60.0, $payment->amountPaid);
        $this->assertSame(0.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
        $this->assertSame(240.0, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('total_earning'));
    }

    #[Test]
    public function a_commission_due_gateway_payment_clears_the_oldest_auction_first_ignores_a_replay_and_moves_an_overpayment_to_withdrawable(): void
    {
        $customerId = $this->customer()->id;
        $first = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 500, shipping: 0, tax: 0, commission: 50, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);
        $second = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 300, shipping: 0, tax: 0, commission: 30, method: ClaimService::METHOD_CASH_ON_DELIVERY, claimStatus: PaymentStatus::UNPAID);
        $this->deliver(auction: $first);
        $this->deliver(auction: $second);

        auction_commission_due_success($this->duePaymentData(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, amount: 60, requestId: 'due-1'));

        $this->assertTrue((bool) $first->fresh()->admin_commission_given);
        $this->assertSame(10.0, (float) $second->fresh()->admin_commission_paid);
        $this->assertSame(20.0, $this->commission(OwnerType::CUSTOMER, $customerId)['due']);

        auction_commission_due_success($this->duePaymentData(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, amount: 60, requestId: 'due-1'));
        $this->assertSame(20.0, $this->commission(OwnerType::CUSTOMER, $customerId)['due']);

        auction_commission_due_success($this->duePaymentData(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, amount: 25, requestId: 'due-2'));

        $this->assertSame(0.0, $this->commission(OwnerType::CUSTOMER, $customerId)['due']);
        $this->assertSame(['auction_balance' => 0.0, 'withdrawable_balance' => 5.0], $this->balances(OwnerType::CUSTOMER, $customerId));
        $overpayment = DB::table('auction_wallet_transactions')->where(['owner_id' => $customerId, 'type' => WalletTransactionType::OVERPAYMENT_CREDIT])->first();
        $this->assertSame([
            [LedgerAccount::PAYMENT_GATEWAY_CLEARING, 5.0, 0.0, null, null],
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 0.0, 5.0, LedgerAccount::PARTY_CUSTOMER, (string) $customerId],
        ], $this->journalLines(key: 'auction_commission_overpaid:'.$overpayment->id));

        $gatewayRow = DB::table('auction_commission_payments')->where('auction_product_id', $first->id)->first();
        $this->assertSame([
            [LedgerAccount::PAYMENT_GATEWAY_CLEARING, 50.0, 0.0, null, null],
            [LedgerAccount::AUCTION_COMMISSION_REVENUE, 0.0, 50.0, null, null],
        ], $this->journalLines(key: 'auction_commission:'.$gatewayRow->id));
    }

    #[Test]
    public function a_customer_withdraw_reserves_the_withdrawable_balance_and_admin_approval_or_denial_settles_it(): void
    {
        $customer = $this->customer();
        $auction = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, bid: 400, shipping: 0, tax: 0, commission: 40, method: self::GATEWAY_METHOD);
        $this->deliver(auction: $auction);
        $this->adjust(OwnerType::CUSTOMER, $customer->id);
        $method = $this->withdrawalMethod();

        $tooMuch = $this->requestWithdraw(customerId: $customer->id, amount: 400, method: $method);
        $this->assertSame(WalletService::REASON_INSUFFICIENT_BALANCE, $tooMuch->outcome);

        $first = $this->requestWithdraw(customerId: $customer->id, amount: 200, method: $method);
        $this->assertSame(WalletService::OUTCOME_OK, $first->outcome);
        $this->assertNull($first->withdraw->auction_product_id);
        $this->assertSame(['withdrawable_balance' => 160.0, 'pending_withdraw' => 200.0], array_intersect_key($this->wallet(OwnerType::CUSTOMER, $customer->id), array_flip(['withdrawable_balance', 'pending_withdraw'])));

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.people.customer.withdraw.status', $first->withdraw->id), ['status' => WithdrawStatus::APPROVED, 'payment_method' => 'cash', 'payment_info' => 'Paid in cash'])
            ->assertRedirect();

        $this->assertSame(['pending_withdraw' => 0.0, 'withdrawn' => 200.0], array_intersect_key($this->wallet(OwnerType::CUSTOMER, $customer->id), array_flip(['pending_withdraw', 'withdrawn'])));
        $payout = AuctionTransaction::query()->where(['user_id' => $customer->id, 'type' => TransactionType::WITHDRAW_PAYOUT])->firstOrFail();
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, 200.0, 0.0, LedgerAccount::PARTY_CUSTOMER, (string) $customer->id],
            [LedgerAccount::BANK, 0.0, 200.0, null, null],
        ], $this->journalLines(key: 'auction_payout:'.$payout->id));

        $second = $this->requestWithdraw(customerId: $customer->id, amount: 160, method: $method);
        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.people.customer.withdraw.status', $second->withdraw->id), ['status' => WithdrawStatus::DENIED_STATUS, 'note' => 'Wrong account'])
            ->assertRedirect();

        $this->assertSame(['withdrawable_balance' => 160.0, 'pending_withdraw' => 0.0], array_intersect_key($this->wallet(OwnerType::CUSTOMER, $customer->id), array_flip(['withdrawable_balance', 'pending_withdraw'])));
        Event::assertDispatched(AuctionWalletWithdrawStatusChangedEvent::class, 2);
    }

    #[Test]
    public function a_pending_old_per_auction_withdraw_keeps_the_auction_out_of_the_wallet_until_admin_denies_it(): void
    {
        $sellerId = $this->seller();
        $auction = $this->soldAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, bid: 200, shipping: 0, tax: 0, commission: 20, method: self::GATEWAY_METHOD);
        $withdrawId = DB::table('auction_withdraws')->insertGetId([
            'owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId, 'auction_product_id' => $auction->id,
            'amount' => 180, 'commission_amount' => 20, 'request_time' => now(), 'status' => WithdrawStatus::PENDING,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->deliver(auction: $auction);

        $this->assertSame(0.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
        $this->assertSame(0.0, $this->commission(OwnerType::SELLER, $sellerId, excludePending: true)['due']);

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.people.vendors.withdraw-list.auction.status', $withdrawId), ['status' => WithdrawStatus::DENIED_STATUS, 'note' => 'Use the wallet'])
            ->assertRedirect();

        $this->assertSame(200.0, $this->wallet(OwnerType::SELLER, $sellerId)['auction_balance']);
        $this->assertSame(20.0, $this->commission(OwnerType::SELLER, $sellerId, excludePending: true)['due']);
    }

    #[Test]
    public function the_backfill_dry_run_saves_nothing_and_the_real_run_credits_delivered_platform_paid_auctions(): void
    {
        $customerId = $this->customer()->id;
        $auction = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 70, shipping: 5, tax: 0, commission: 7, method: self::GATEWAY_METHOD);
        DB::table('auction_products')->where('id', $auction->id)->update(['delivery_status' => DeliveryStatus::DELIVERED, 'auction_current_status' => AuctionStatus::DELIVERED]);

        Artisan::call('auction:wallet-backfill', ['--dry-run' => true]);
        $this->assertSame(0.0, $this->wallet(OwnerType::CUSTOMER, $customerId)['auction_balance']);

        Artisan::call('auction:wallet-backfill');
        $this->assertSame(75.0, $this->wallet(OwnerType::CUSTOMER, $customerId)['auction_balance']);

        Artisan::call('auction:wallet-backfill');
        $this->assertSame(75.0, $this->wallet(OwnerType::CUSTOMER, $customerId)['auction_balance']);
    }

    #[Test]
    public function the_backfill_moves_a_balance_left_in_the_auction_wallet_once_nothing_is_due(): void
    {
        $customerId = $this->customer()->id;
        $auction = $this->soldAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, bid: 70, shipping: 5, tax: 0, commission: 7, method: self::GATEWAY_METHOD);
        $this->deliver(auction: $auction);
        DB::table('auction_products')->where('id', $auction->id)->update(['admin_commission_paid' => 7, 'admin_commission_given' => 1]);

        Artisan::call('auction:wallet-backfill', ['--dry-run' => true]);
        $this->assertSame(['auction_balance' => 75.0, 'withdrawable_balance' => 0.0], $this->balances(OwnerType::CUSTOMER, $customerId));

        Artisan::call('auction:wallet-backfill');
        $this->assertSame(['auction_balance' => 0.0, 'withdrawable_balance' => 75.0], $this->balances(OwnerType::CUSTOMER, $customerId));
    }

    private function soldAuction(string $ownerType, int $ownerId, float $bid, float $shipping, float $tax, float $commission, string $method, string $claimStatus = PaymentStatus::PAID): AuctionProduct
    {
        $winner = $this->customer();

        $auctionId = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::ON_THE_WAY,
            'delivery_status' => DeliveryStatus::ON_THE_WAY,
            'current_highest_bid_amount' => $bid,
            'shipping_fee' => $shipping,
            'total_tax_amount' => $tax,
            'winner_user_id' => $winner->id,
            'admin_commission' => $commission,
            'admin_commission_given' => 0,
        ])->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_amount' => $bid,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2)->subHour(),
            'created_at' => now()->subDays(2)->subHour(),
            'updated_at' => now()->subDays(2)->subHour(),
        ]);

        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);

        AuctionTransaction::query()->create([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_id' => $bidId,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => $bid + $shipping + $tax,
            'payment_method' => $method,
            'payment_status' => $claimStatus,
        ]);

        return AuctionProduct::query()->findOrFail($auctionId);
    }

    private function forgetWalletStart(): void
    {
        DB::table('business_settings')->where('type', ProductService::WALLET_STARTED_AT_SETTING)->delete();
        forgetWebConfig();
    }

    private function deliver(AuctionProduct $auction): void
    {
        $outcome = app(ProductService::class)->updateDeliveryStatus(
            params: ['id' => $auction->id, 'owner_type' => $auction->owner_type, 'owner_id' => $auction->owner_id],
            deliveryStatus: DeliveryStatus::DELIVERED,
            enforceTransitions: false,
        );

        $this->assertSame(ProductService::OUTCOME_OK, $outcome);
    }

    private function adjust(string $ownerType, int $ownerId): AuctionWalletAdjustmentRequestedEvent
    {
        $event = new AuctionWalletAdjustmentRequestedEvent(ownerType: $ownerType, ownerId: $ownerId);
        event($event);

        return $event;
    }

    private function requestWithdraw(int $customerId, float $amount, object $method): AuctionWalletWithdrawRequestedEvent
    {
        $event = new AuctionWalletWithdrawRequestedEvent(
            customerId: $customerId,
            amount: $amount,
            withdrawalMethod: $method,
            submittedFields: ['account_number' => '12345'],
            transactionNote: null,
        );
        event($event);

        return $event;
    }

    private function wallet(string $ownerType, int $ownerId): array
    {
        return app(WalletService::class)->getSummary(ownerType: $ownerType, ownerId: $ownerId);
    }

    private function balances(string $ownerType, int $ownerId): array
    {
        return array_intersect_key($this->wallet($ownerType, $ownerId), array_flip(['auction_balance', 'withdrawable_balance']));
    }

    private function commission(string $ownerType, int $ownerId, bool $excludePending = false): array
    {
        $excluded = $excludePending
            ? DB::table('auction_withdraws')->where(['owner_type' => $ownerType, 'owner_id' => $ownerId, 'status' => WithdrawStatus::PENDING])->whereNotNull('auction_product_id')->pluck('auction_product_id')->all()
            : [];

        return app(ProductService::class)->getOwnerCommissionTotals(ownerType: $ownerType, ownerId: $ownerId, excludedIds: $excluded);
    }

    private function duePaymentData(string $ownerType, int $ownerId, float $amount, string $requestId): array
    {
        return [
            'id' => $requestId,
            'is_paid' => 1,
            'payer_id' => $ownerId,
            'payment_amount' => $amount,
            'payment_method' => self::GATEWAY_METHOD,
            'transaction_id' => 'txn-'.$requestId,
            'additional_data' => json_encode(['payer_type' => $ownerType, 'base_amount' => $amount]),
        ];
    }

    private function withdrawalMethod(): object
    {
        $id = DB::table('withdrawal_methods')->insertGetId([
            'method_name' => 'Wallet Test Bank',
            'method_fields' => json_encode([['input_type' => 'string', 'input_name' => 'account_number', 'placeholder' => 'Account', 'is_required' => 1]]),
            'is_default' => 0,
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return WithdrawalMethod::query()->findOrFail($id);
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

    private function seller(): int
    {
        return (int) $this->seedApiSeller()['id'];
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Wallet Customer',
            'f_name' => 'Wallet',
            'l_name' => 'Customer',
            'email' => "auction.wallet.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700900'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Wallet Admin', 'email' => 'auction.wallet.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}
