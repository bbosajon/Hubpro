<?php

namespace Tests\Feature\Auction;

use App\Enums\LedgerAccount;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WalletTransactionType;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionCommissionDueOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflineApprovalRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflineRejectionRequestedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Events\AuctionWalletAdjustmentRequestedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\VendorWalletStatsService;
use Modules\Auction\app\Services\New\Wallet\WalletService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class WalletOfflineDueTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use PinsBusinessSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionClaimPaymentVerifiedEvent::class, AuctionDeliveryStatusChangedEvent::class]);
        $this->pinBusinessSetting(type: 'offline_payment', value: ['status' => 1]);
        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    #[Test]
    public function an_offline_due_payment_waits_for_admin_and_locks_every_other_way_to_pay_the_due(): void
    {
        $sellerId = $this->seller();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 40);
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 60);

        $submission = $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod());

        $this->assertSame(WalletService::OUTCOME_OK, $submission->outcome);
        $this->assertSame(100.0, $submission->amount);
        $request = DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->sole();
        $this->assertNull($request->auction_product_id);
        $this->assertSame(CommissionService::METHOD_OFFLINE, $request->payment_method);
        $this->assertSame(CommissionPaymentStatus::PENDING, $request->payment_status);
        $this->assertSame('ACC-1', json_decode($request->payment_info, true)['account_number']);

        $this->assertSame(WalletService::REASON_DUE_PAYMENT_IN_REVIEW, $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod())->outcome);
        $adjustment = new AuctionWalletAdjustmentRequestedEvent(ownerType: OwnerType::SELLER, ownerId: $sellerId);
        event($adjustment);
        $this->assertSame(WalletService::REASON_DUE_PAYMENT_IN_REVIEW, $adjustment->outcome);
        $this->assertSame(100.0, $this->due(OwnerType::SELLER, $sellerId));
    }

    #[Test]
    public function approving_an_offline_due_payment_settles_each_auction_once_with_a_bank_journal_per_auction(): void
    {
        $sellerId = $this->seller();
        $older = $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 40);
        $newer = $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 60);
        $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod());
        $requestId = DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->value('id');

        $this->assertSame(CommissionService::OUTCOME_OK, $this->approve(paymentId: $requestId)->outcome);
        $this->assertSame(CommissionService::REASON_NOT_PENDING, $this->approve(paymentId: $requestId)->outcome);

        $this->assertSame(CommissionPaymentStatus::APPROVED, DB::table('auction_commission_payments')->where('id', $requestId)->value('payment_status'));
        $this->assertSame(0.0, $this->due(OwnerType::SELLER, $sellerId));
        $this->assertTrue((bool) $older->fresh()->admin_commission_given);
        $this->assertTrue((bool) $newer->fresh()->admin_commission_given);

        foreach ([$older->id => 40.0, $newer->id => 60.0] as $auctionId => $amount) {
            $allocation = DB::table('auction_commission_payments')->where('auction_product_id', $auctionId)->sole();
            $this->assertSame(CommissionService::METHOD_OFFLINE, $allocation->payment_method);
            $this->assertSame(CommissionPaymentStatus::PAID, $allocation->payment_status);
            $this->assertSame([
                [LedgerAccount::BANK, $amount, 0.0, null, null],
                [LedgerAccount::AUCTION_COMMISSION_REVENUE, 0.0, $amount, null, null],
            ], $this->journalLines(key: 'auction_commission:'.$allocation->id));
        }

        $this->assertSame([], $this->journalLines(key: 'auction_commission:'.$requestId));
        $this->assertSame(2, DB::table('auction_wallet_transactions')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId, 'type' => WalletTransactionType::COMMISSION_DUE_PAID])->count());
        $this->assertSame(100.0, app(CommissionService::class)->sumSettledByOwner(ownerType: OwnerType::SELLER, ownerId: $sellerId));
    }

    #[Test]
    public function rejecting_an_offline_due_payment_keeps_the_due_and_lets_the_payer_send_a_new_one(): void
    {
        $customerId = $this->customer()->id;
        $auction = $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, commission: 25);
        $this->submit(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, methodId: $this->offlineMethod());
        $requestId = DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customerId])->value('id');

        $rejection = new AuctionCommissionOfflineRejectionRequestedEvent(commissionPaymentId: $requestId, rejectionNote: 'Wrong reference');
        event($rejection);

        $this->assertSame(CommissionService::OUTCOME_OK, $rejection->outcome);
        $this->assertSame(CommissionPaymentStatus::REJECTED, DB::table('auction_commission_payments')->where('id', $requestId)->value('payment_status'));
        $this->assertSame(25.0, $this->due(OwnerType::CUSTOMER, $customerId));
        $this->assertFalse((bool) $auction->fresh()->admin_commission_given);
        $this->assertSame(WalletService::OUTCOME_OK, $this->submit(ownerType: OwnerType::CUSTOMER, ownerId: $customerId, methodId: $this->offlineMethod())->outcome);
    }

    #[Test]
    public function approval_is_refused_when_the_due_dropped_below_the_offline_amount(): void
    {
        $sellerId = $this->seller();
        $auction = $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 50);
        $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod());
        $requestId = DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->value('id');
        DB::table('auction_products')->where('id', $auction->id)->update(['admin_commission_paid' => 30]);

        $this->assertSame(CommissionService::REASON_DUE_CHANGED, $this->approve(paymentId: $requestId)->outcome);
        $this->assertSame(CommissionPaymentStatus::PENDING, DB::table('auction_commission_payments')->where('id', $requestId)->value('payment_status'));
        $this->assertSame(0, DB::table('auction_commission_payments')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function an_inactive_method_a_missing_required_field_or_nothing_due_writes_nothing(): void
    {
        $sellerId = $this->seller();

        $this->assertSame(WalletService::REASON_NOTHING_DUE, $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod())->outcome);

        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 10);

        $this->assertSame(WalletService::REASON_OFFLINE_METHOD_INVALID, $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod(status: 0))->outcome);
        $this->assertSame(WalletService::REASON_OFFLINE_FIELDS_MISSING, $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod(), input: ['payment_note' => 'paid'])->outcome);

        $this->pinBusinessSetting(type: 'offline_payment', value: ['status' => 0]);
        $this->assertSame(WalletService::REASON_OFFLINE_METHOD_INVALID, $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod())->outcome);

        $this->assertSame(0, DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->count());
    }

    #[Test]
    public function an_old_per_auction_offline_payment_holds_only_its_own_auction_and_the_rest_can_still_be_paid(): void
    {
        $sellerId = $this->seller();
        $held = $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 17);
        $free = $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 21);
        DB::table('auction_commission_payments')->insert([
            'auction_product_id' => $held->id,
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $sellerId,
            'amount' => 17,
            'payment_method' => CommissionService::METHOD_OFFLINE,
            'payment_status' => CommissionPaymentStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(21.0, (float) app(VendorWalletStatsService::class)->getOwnerStats(ownerType: OwnerType::SELLER, ownerId: $sellerId)['auction_commission_due']);

        $submission = $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod());
        $this->assertSame(WalletService::OUTCOME_OK, $submission->outcome);
        $this->assertSame(21.0, $submission->amount);

        $requestId = DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->whereNull('auction_product_id')->value('id');
        $this->assertSame(CommissionService::OUTCOME_OK, $this->approve(paymentId: $requestId)->outcome);

        $this->assertTrue((bool) $free->fresh()->admin_commission_given);
        $this->assertFalse((bool) $held->fresh()->admin_commission_given);
        $this->assertSame(1, DB::table('auction_commission_payments')->where('auction_product_id', $held->id)->count());
    }

    #[Test]
    public function the_customer_api_sends_an_offline_due_payment_and_then_reports_it_in_review(): void
    {
        $customer = $this->customer();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, commission: 15);
        Passport::actingAs($customer, [], 'api');

        $missing = $this->postJson($this->url('auction/wallet/pay-due'), ['payment_method' => CommissionService::METHOD_OFFLINE]);
        $missing->assertStatus(422);

        $submitted = $this->postJson($this->url('auction/wallet/pay-due'), [
            'payment_method' => CommissionService::METHOD_OFFLINE,
            'method_id' => $this->offlineMethod(),
            'method_informations' => ['account_number' => 'ACC-9'],
            'payment_note' => 'sent by bank',
        ]);
        $submitted->assertOk();
        $this->assertSame('auction_wallet_due_offline_submitted_200', $submitted->json('identical_code'));
        $this->assertEquals(15, $submitted->json('content.data.amount'));

        $again = $this->postJson($this->url('auction/wallet/pay-due'), [
            'payment_method' => CommissionService::METHOD_OFFLINE,
            'method_id' => $this->offlineMethod(),
            'method_informations' => ['account_number' => 'ACC-9'],
        ]);
        $again->assertStatus(409);
        $this->assertSame('auction_wallet_due_payment_in_review_409', $again->json('identical_code'));

        $wallet = $this->getJson($this->url('auction/wallet'));
        $wallet->assertOk();
        $this->assertTrue($wallet->json('content.data.is_due_payment_in_review'));
        $this->assertFalse($wallet->json('content.data.can_pay_due'));
    }

    public static function themes(): array
    {
        return [['default'], ['theme_aster']];
    }

    #[Test]
    #[DataProvider('themes')]
    public function the_wallet_page_shows_the_due_payment_waiting_for_approval_instead_of_the_pay_due_prompt(string $theme): void
    {
        config(['app.theme' => $theme]);
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->applyHttpViewSettings();
        $customer = $this->customer();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, commission: 30);

        $this->walletPage(customer: $customer)
            ->assertSee('Pay the commission due and finish the wallet adjustment before you withdraw')
            ->assertSee('data-bs-target="#auction-wallet-pay-due-modal"', false);

        $this->assertSame(WalletService::OUTCOME_OK, $this->submit(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, methodId: $this->offlineMethod())->outcome);

        $this->walletPage(customer: $customer)
            ->assertSee('Pending approval')
            ->assertSee('An offline commission payment is waiting for admin approval')
            ->assertDontSee('Pay the commission due and finish the wallet adjustment before you withdraw')
            ->assertDontSee('data-bs-target="#auction-wallet-pay-due-modal"', false);
    }

    #[Test]
    public function the_old_seller_api_sends_an_offline_due_payment_to_pay_commission_due(): void
    {
        $seller = $this->seedV6Seller();
        $sellerId = (int) $seller['id'];
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 20);
        $offlinePayment = [
            'payment_method' => CommissionService::METHOD_OFFLINE,
            'method_id' => $this->offlineMethod(),
            'method_informations' => ['account_number' => 'ACC-7'],
            'payment_note' => 'sent by bank',
        ];

        $submitted = $this->postJson($this->url('auction/seller/wallet/pay-due'), $offlinePayment, $this->bearer($seller['token']));

        $submitted->assertOk();
        $this->assertSame('auction_wallet_due_offline_submitted_200', $submitted->json('identical_code'));
        $this->assertSame(1, DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->where('payment_status', 'pending')->where('auction_commission_amount', 20)->count());
        $this->assertSame(0, DB::table('auction_commission_payments')->where('owner_type', OwnerType::SELLER)->where('owner_id', $sellerId)->where('payment_method', CommissionService::METHOD_OFFLINE)->count());

        $again = $this->postJson($this->url('auction/seller/wallet/pay-due'), $offlinePayment, $this->bearer($seller['token']));
        $again->assertStatus(409);
        $this->assertSame('auction_wallet_due_payment_in_review_409', $again->json('identical_code'));

        $wallet = $this->getJson($this->url('auction/seller/wallet'), $this->bearer($seller['token']));
        $this->assertTrue($wallet->json('content.data.is_due_payment_in_review'));
    }

    #[Test]
    public function a_pending_old_vendor_offline_payment_is_listed_with_the_other_pending_payments_and_approved_there(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->seller();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 25);
        $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('auction_commission_payments')->where('owner_type', OwnerType::SELLER)->where('owner_id', $sellerId)->where('payment_status', CommissionPaymentStatus::PENDING)->value('id');

        $list = $this->actingAs($this->admin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.commission-due-payments.index'));

        $list->assertOk();
        $list->assertDontSee('Auction offline payments');
        $list->assertSee(route('admin.people.vendors.commission-due-payments.auction.approve', ['id' => $paymentId]), false);
        $list->assertSee('reject-auction-commission-'.$paymentId, false);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.vendors.commission-due-payments.auction.approve', ['id' => $paymentId]))
            ->assertOk()
            ->assertJson(['message' => 'Commission due payment approved']);

        $this->assertSame(CommissionPaymentStatus::APPROVED, DB::table('auction_commission_payments')->where('id', $paymentId)->value('payment_status'));
        $this->assertEqualsWithDelta(0.0, $this->due(ownerType: OwnerType::SELLER, ownerId: $sellerId), 0.0001);
    }

    #[Test]
    public function the_vendor_review_page_cannot_approve_or_reject_a_customer_offline_payment(): void
    {
        $customer = $this->customer();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, commission: 15);
        $this->submit(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('auction_commission_payments')->where('owner_type', OwnerType::CUSTOMER)->where('owner_id', $customer->id)->value('id');

        $this->actingAs($this->admin(), 'admin')->post(route('admin.people.vendors.commission-due-payments.auction.approve', ['id' => $paymentId]))->assertOk()->assertJsonStructure(['error']);
        $this->actingAs($this->admin(), 'admin')->post(route('admin.people.vendors.commission-due-payments.auction.reject', ['id' => $paymentId]), ['rejection_note' => 'no'])->assertOk()->assertJsonStructure(['error']);

        $this->assertSame(CommissionPaymentStatus::PENDING, DB::table('auction_commission_payments')->where('id', $paymentId)->value('payment_status'));
    }

    #[Test]
    public function the_customer_commission_due_list_links_each_payment_to_its_details_page(): void
    {
        $this->applyHttpViewSettings();
        $customer = $this->customer();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, commission: 15);
        $this->submit(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('auction_commission_payments')->where('owner_type', OwnerType::CUSTOMER)->where('owner_id', $customer->id)->where('payment_status', CommissionPaymentStatus::PENDING)->value('id');

        $list = $this->actingAs($this->admin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.customer.offline-commission-payments.index'));

        $list->assertOk();
        $list->assertSee('Customer commission due payments');
        $list->assertSee(route('admin.people.customer.offline-commission-payments.view', ['id' => $paymentId]), false);

        $details = $this->actingAs($this->admin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.customer.offline-commission-payments.view', ['id' => $paymentId]));

        $details->assertOk();
        $details->assertSee('Commission due payment details');
        $details->assertSee('Customer information');
        $details->assertSee('ACC-1');
        $details->assertSee('paid at branch');
        $details->assertSee('rejectCommissionModal-'.$paymentId, false);
    }

    #[Test]
    public function rejecting_and_approving_a_customer_payment_answer_the_toast_message_as_json(): void
    {
        $customer = $this->customer();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, commission: 15);
        $this->submit(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('auction_commission_payments')->where('owner_type', OwnerType::CUSTOMER)->where('owner_id', $customer->id)->where('payment_status', CommissionPaymentStatus::PENDING)->value('id');

        $this->actingAs($this->admin(), 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.people.customer.offline-commission-payments.reject'), ['id' => $paymentId, 'rejection_note' => 'wrong account'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertExactJson(['message' => 'Commission due payment rejected']);

        $this->actingAs($this->admin(), 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.people.customer.offline-commission-payments.approve'), ['id' => $paymentId], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertExactJson(['error' => 'This commission payment is no longer waiting for approval']);

        $this->assertSame(CommissionPaymentStatus::REJECTED, DB::table('auction_commission_payments')->where('id', $paymentId)->value('payment_status'));
    }

    #[Test]
    public function the_customer_commission_due_details_page_does_not_open_a_vendor_payment(): void
    {
        $sellerId = $this->seller();
        $this->deliveredCashOnDeliveryAuction(ownerType: OwnerType::SELLER, ownerId: $sellerId, commission: 25);
        $this->submit(ownerType: OwnerType::SELLER, ownerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('auction_commission_payments')->where('owner_type', OwnerType::SELLER)->where('owner_id', $sellerId)->value('id');

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.customer.offline-commission-payments.view', ['id' => $paymentId]))
            ->assertRedirect(route('admin.people.customer.offline-commission-payments.index'));
    }

    #[Test]
    public function the_vendor_offline_commission_payments_page_is_gone_and_the_customer_page_stays(): void
    {
        $this->assertFalse(Route::has('admin.people.vendors.offline-commission-payments.index'));
        $this->assertTrue(Route::has('admin.people.customer.offline-commission-payments.index'));
    }

    private function admin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail();
    }

    private function walletPage(User $customer): TestResponse
    {
        return $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.wallet.index'))
            ->assertOk();
    }

    private function submit(string $ownerType, int $ownerId, int $methodId, array $input = ['account_number' => 'ACC-1', 'payment_note' => 'paid at branch']): AuctionCommissionDueOfflinePaymentRequestedEvent
    {
        $event = new AuctionCommissionDueOfflinePaymentRequestedEvent(ownerType: $ownerType, ownerId: $ownerId, offlineMethodId: $methodId, input: $input);
        event($event);

        return $event;
    }

    private function approve(int|string $paymentId): AuctionCommissionOfflineApprovalRequestedEvent
    {
        $event = new AuctionCommissionOfflineApprovalRequestedEvent(commissionPaymentId: $paymentId);
        event($event);

        return $event;
    }

    private function due(string $ownerType, int $ownerId): float
    {
        return (float) app(ProductService::class)->getOwnerCommissionTotals(ownerType: $ownerType, ownerId: $ownerId)['due'];
    }

    private function deliveredCashOnDeliveryAuction(string $ownerType, int $ownerId, float $commission): AuctionProduct
    {
        $winner = $this->customer();
        $auctionId = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::ON_THE_WAY,
            'delivery_status' => DeliveryStatus::ON_THE_WAY,
            'current_highest_bid_amount' => 500,
            'shipping_fee' => 0,
            'total_tax_amount' => 0,
            'winner_user_id' => $winner->id,
            'admin_commission' => $commission,
            'admin_commission_given' => 0,
        ])->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_amount' => 500,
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
            'amount' => 500,
            'payment_method' => ClaimService::METHOD_CASH_ON_DELIVERY,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        $outcome = app(ProductService::class)->updateDeliveryStatus(
            params: ['id' => $auctionId, 'owner_type' => $ownerType, 'owner_id' => $ownerId],
            deliveryStatus: DeliveryStatus::DELIVERED,
            enforceTransitions: false,
        );
        $this->assertSame(ProductService::OUTCOME_OK, $outcome);

        return AuctionProduct::query()->findOrFail($auctionId);
    }

    private function offlineMethod(int $status = 1): int
    {
        return DB::table('offline_payment_methods')->insertGetId([
            'method_name' => 'Commission bank '.uniqid(),
            'method_fields' => json_encode([['input_name' => 'bank_account', 'input_data' => '001-22']]),
            'method_informations' => json_encode([['customer_input' => 'account_number', 'customer_placeholder' => 'Account', 'is_required' => 1]]),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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
            'name' => 'Offline Due Customer',
            'f_name' => 'Offline',
            'l_name' => 'Customer',
            'email' => "auction.offline.due.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700800'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
