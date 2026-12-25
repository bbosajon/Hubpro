<?php

namespace Tests\Feature\Auction;

use App\Contracts\VendorAccountDeletionGuard;
use App\Enums\AuthErrorCode;
use App\Models\Seller;
use App\Services\BusinessModule\NullVendorAccountDeletionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\CustomerAccountDeletionGuard;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use Modules\Auction\app\Services\New\VendorAccountDeletionGuard as AuctionVendorAccountDeletionGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class VendorAccountDeletionGuardTest extends ContractTestCase
{
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const AMOUNT = 75.0;

    private const COMMISSION = 12.5;

    private const DELETE_ENDPOINT = 'api/v6/seller/account';

    private static int $sellerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rememberLanguageFiles();
        Event::fake([AuctionPaymentRefundDueEvent::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function auction_binds_its_vendor_deletion_guard(): void
    {
        $this->assertInstanceOf(AuctionVendorAccountDeletionGuard::class, app(VendorAccountDeletionGuard::class));
    }

    public static function runningAuctions(): array
    {
        return [
            'upcoming' => [['auction_current_status' => AuctionStatus::UPCOMING, 'start_time' => now()->addDay(), 'end_time' => now()->addDays(2)]],
            'live' => [['auction_current_status' => AuctionStatus::LIVE, 'start_time' => now()->subHour(), 'end_time' => now()->addDay()]],
        ];
    }

    #[Test]
    #[DataProvider('runningAuctions')]
    public function a_seller_with_a_running_auction_cannot_delete_the_account(array $auction): void
    {
        $seller = $this->seller();
        $this->sellerAuction(seller: $seller, overrides: $auction);

        $this->assertBlocked(seller: $seller, reason: AuctionVendorAccountDeletionGuard::REASON_AUCTION_ACTIVE);
    }

    #[Test]
    public function an_auction_waiting_for_the_winner_claim_blocks_the_seller(): void
    {
        $seller = $this->seller();
        $this->sellerAuction(seller: $seller, overrides: [
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subHour(),
        ]);

        $this->assertSame(
            AuctionVendorAccountDeletionGuard::REASON_AUCTION_ACTIVE,
            app(VendorAccountDeletionGuard::class)->blockingReason(sellerId: (int) $seller->id),
        );
    }

    public static function undeliveredSales(): array
    {
        return [
            'awaiting shipment' => [null],
            'ready to deliver' => [DeliveryStatus::READY_TO_DELIVERY],
            'on the way' => [DeliveryStatus::ON_THE_WAY],
        ];
    }

    #[Test]
    #[DataProvider('undeliveredSales')]
    public function a_sold_auction_not_yet_delivered_blocks_the_seller(?string $deliveryStatus): void
    {
        $seller = $this->seller();
        $this->soldAuction(seller: $seller, overrides: ['delivery_status' => $deliveryStatus, 'admin_commission_given' => 1]);

        $this->assertBlocked(seller: $seller, reason: AuctionVendorAccountDeletionGuard::REASON_FULFILLMENT_PENDING);
    }

    #[Test]
    public function an_unpaid_auction_commission_blocks_the_seller(): void
    {
        $seller = $this->seller();
        $this->soldAuction(seller: $seller, overrides: ['delivery_status' => DeliveryStatus::DELIVERED, 'admin_commission_given' => 0]);

        $this->assertBlocked(seller: $seller, reason: AuctionVendorAccountDeletionGuard::REASON_COMMISSION_UNSETTLED);
    }

    #[Test]
    public function a_commission_payment_in_admin_review_blocks_the_seller_before_the_unsettled_commission(): void
    {
        $seller = $this->seller();
        $auctionId = $this->soldAuction(seller: $seller, overrides: ['delivery_status' => DeliveryStatus::DELIVERED, 'admin_commission_given' => 0]);
        $this->commissionPayment(seller: $seller, auctionId: $auctionId, status: CommissionPaymentStatus::PENDING);

        $this->assertBlocked(seller: $seller, reason: AuctionVendorAccountDeletionGuard::REASON_COMMISSION_IN_REVIEW);
    }

    #[Test]
    public function a_pending_auction_withdraw_blocks_the_seller(): void
    {
        $seller = $this->seller();
        $auctionId = $this->soldAuction(seller: $seller, overrides: ['delivery_status' => DeliveryStatus::DELIVERED, 'admin_commission_given' => 1]);
        $this->withdraw(seller: $seller, auctionId: $auctionId, status: WithdrawStatus::PENDING);

        $this->assertBlocked(seller: $seller, reason: AuctionVendorAccountDeletionGuard::REASON_WITHDRAW_PENDING);
    }

    #[Test]
    public function a_seller_owed_a_commission_refund_cannot_delete_the_account(): void
    {
        $seller = $this->seller();
        $this->commissionRefundDue(seller: $seller);

        $this->assertBlocked(seller: $seller, reason: AuctionVendorAccountDeletionGuard::REASON_REFUND_PENDING);
    }

    #[Test]
    public function a_seller_with_only_finished_auctions_can_delete_the_account(): void
    {
        $seller = $this->seller();
        $ended = ['start_time' => now()->subDays(3), 'end_time' => now()->subDays(2)];
        $this->sellerAuction(seller: $seller, overrides: [...$ended, 'auction_current_status' => AuctionStatus::UNSOLD, 'admin_commission' => self::COMMISSION, 'admin_commission_given' => 0]);
        $this->sellerAuction(seller: $seller, overrides: [...$ended, 'auction_current_status' => AuctionStatus::CANCELED, 'is_canceled' => 1]);
        $this->sellerAuction(seller: $seller, overrides: ['auction_current_status' => ApprovalStatus::REJECTED, 'approval_status' => ApprovalStatus::REJECTED]);
        $deliveredId = $this->soldAuction(seller: $seller, overrides: ['delivery_status' => DeliveryStatus::DELIVERED, 'admin_commission_given' => 1]);
        $this->commissionPayment(seller: $seller, auctionId: $deliveredId, status: CommissionPaymentStatus::APPROVED);
        $this->withdraw(seller: $seller, auctionId: $deliveredId, status: WithdrawStatus::APPROVED);
        $this->withdraw(seller: $seller, auctionId: $deliveredId, status: WithdrawStatus::DENIED_STATUS);

        $this->assertNull(app(VendorAccountDeletionGuard::class)->blockingReason(sellerId: (int) $seller->id));

        $this->deleteAccount(seller: $seller)
            ->assertOk()
            ->assertJsonPath('identical_code', 'account_deleted_200');

        $this->assertFalse(DB::table('sellers')->where('id', $seller->id)->exists());
    }

    #[Test]
    public function another_sellers_open_auction_obligations_do_not_block_this_seller(): void
    {
        $seller = $this->seller();
        $other = $this->seller();
        $this->sellerAuction(seller: $other);
        $soldId = $this->soldAuction(seller: $other, overrides: ['delivery_status' => null, 'admin_commission_given' => 0]);
        $this->commissionPayment(seller: $other, auctionId: $soldId, status: CommissionPaymentStatus::PENDING);
        $this->withdraw(seller: $other, auctionId: $soldId, status: WithdrawStatus::PENDING);
        $this->commissionRefundDue(seller: $other);
        $this->seedAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $seller->id]);

        $this->assertNotNull(app(VendorAccountDeletionGuard::class)->blockingReason(sellerId: (int) $other->id));

        $this->deleteAccount(seller: $seller)->assertOk();
    }

    #[Test]
    public function a_seller_whose_refund_was_paid_out_can_delete_the_account(): void
    {
        $seller = $this->seller();
        $transaction = $this->commissionRefundDue(seller: $seller);
        app(TransactionService::class)->markRefunded(id: $transaction->id, refundedBy: 1, refundReference: 'SELLER-REFUND-1');

        $this->assertNull(app(VendorAccountDeletionGuard::class)->blockingReason(sellerId: (int) $seller->id));

        $this->deleteAccount(seller: $seller)
            ->assertOk()
            ->assertJsonPath('identical_code', 'account_deleted_200');

        $this->assertFalse(DB::table('sellers')->where('id', $seller->id)->exists());
    }

    #[Test]
    public function a_refund_owed_to_a_customer_with_the_same_id_does_not_block_the_seller(): void
    {
        $seller = $this->seller();
        app(TransactionService::class)->recordRefundDue(
            auctionProductId: $this->seedAuction()->id,
            customerId: $seller->id,
            type: TransactionType::AUCTION_PAYMENT,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: null,
            paymentRequestId: 'customer-refund-'.$seller->id,
            reason: 'not-eligible',
        );

        $this->assertNull(app(VendorAccountDeletionGuard::class)->blockingReason(sellerId: (int) $seller->id));
        $this->deleteAccount(seller: $seller)->assertOk();
    }

    #[Test]
    public function the_customer_guard_still_ignores_a_refund_owed_to_a_seller(): void
    {
        $seller = $this->seller();
        $this->commissionRefundDue(seller: $seller);

        $this->assertNull(app(CustomerAccountDeletionGuard::class)->blockingReason(customerId: (int) $seller->id));
    }

    #[Test]
    public function the_null_guard_lets_a_seller_with_open_auctions_delete_the_account(): void
    {
        $seller = $this->seller();
        $this->sellerAuction(seller: $seller);
        $this->commissionRefundDue(seller: $seller);
        $this->app->instance(VendorAccountDeletionGuard::class, new NullVendorAccountDeletionGuard);

        $this->deleteAccount(seller: $seller)->assertOk();

        $this->assertFalse(DB::table('sellers')->where('id', $seller->id)->exists());
    }

    private function assertBlocked(Seller $seller, string $reason): void
    {
        $this->assertSame($reason, app(VendorAccountDeletionGuard::class)->blockingReason(sellerId: (int) $seller->id));

        $this->deleteAccount(seller: $seller)
            ->assertForbidden()
            ->assertJsonPath('identical_code', config($reason.'.identical_code'))
            ->assertJsonPath('errors.0.error_code', AuthErrorCode::ACCOUNT_DELETE_BLOCKED);

        $this->assertTrue(DB::table('sellers')->where('id', $seller->id)->exists());
    }

    private function sellerAuction(Seller $seller, array $overrides = []): int
    {
        return $this->seedAuction([...['owner_type' => OwnerType::SELLER, 'owner_id' => $seller->id], ...$overrides])->id;
    }

    private function soldAuction(Seller $seller, array $overrides): int
    {
        return $this->sellerAuction(seller: $seller, overrides: [
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'winner_user_id' => $this->customerId(),
            'admin_commission' => self::COMMISSION,
            ...$overrides,
        ]);
    }

    private function commissionPayment(Seller $seller, int $auctionId, string $status): void
    {
        DB::table('auction_commission_payments')->insert([
            'auction_product_id' => $auctionId,
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $seller->id,
            'amount' => self::COMMISSION,
            'payment_method' => CommissionService::METHOD_OFFLINE,
            'payment_status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function withdraw(Seller $seller, int $auctionId, string $status): void
    {
        DB::table('auction_withdraws')->insert([
            'auction_product_id' => $auctionId,
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $seller->id,
            'amount' => self::AMOUNT,
            'commission_amount' => 0,
            'request_time' => now(),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function commissionRefundDue(Seller $seller): AuctionTransaction
    {
        return app(TransactionService::class)->recordRefundDue(
            auctionProductId: $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller->id, 'auction_current_status' => AuctionStatus::DELIVERED, 'start_time' => now()->subDays(2), 'end_time' => now()->subDay()])->id,
            customerId: $seller->id,
            type: TransactionType::COMMISSION_PAYMENT,
            amount: self::AMOUNT,
            paymentMethod: 'stripe',
            transactionRef: 'seller-deletion-refund-'.$seller->id,
            paymentRequestId: null,
            reason: 'already-paid',
            payerType: OwnerType::SELLER,
        );
    }

    private function customerId(): int
    {
        return (int) DB::table('users')->insertGetId([
            'f_name' => 'Auction',
            'l_name' => 'Winner',
            'email' => 'auction.winner.'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1700'.random_int(1000000, 9999999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function deleteAccount(Seller $seller): TestResponse
    {
        return $this->deleteJson(self::DELETE_ENDPOINT, [], [...$this->sellerHeaders($seller), 'lang' => 'en']);
    }

    private function seller(): Seller
    {
        $batch = ++self::$sellerBatch;
        $sellerId = (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Deleting',
            'l_name' => 'Seller',
            'phone' => '+17004999'.str_pad((string) $batch, 3, '0', STR_PAD_LEFT),
            'email' => 'auction.deleting.seller.'.$batch.'.'.Str::lower(Str::random(6)).'@example.test',
            'password' => bcrypt('password'),
            'status' => 'approved',
            'auth_token' => Str::random(50),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Seller::query()->findOrFail($sellerId);
    }
}
