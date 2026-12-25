<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class ClaimPaymentStatusTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private const WINNING_BID = 100.0;

    private const SHIPPING_FEE = 20.0;

    private const TAX = 10.0;

    private const CLAIM_TOTAL = 130.0;

    private const GATEWAY_METHOD = 'stripe';

    private const CAPTURED_MESSAGE = 'This claim payment was collected through the platform and cannot be marked unpaid';

    private const WITHDRAW_MESSAGE = 'This claim payment cannot be marked unpaid while a withdraw request for this auction is pending or approved';

    private const NOT_ADMIN_MESSAGE = 'Only auction owner can update order status and payment status';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('business_settings')->updateOrInsert(['type' => 'auction_entry_fee_amount_status'], ['value' => 0]);
        forgetWebConfig();

        Event::fake([AuctionClaimPaymentVerifiedEvent::class, AuctionDeliveryStatusChangedEvent::class]);
    }

    public static function capturedClaimsRefusedOverV6(): array
    {
        return [
            'gateway' => [self::GATEWAY_METHOD, 'auction_claim_payment_captured_409', 409],
            'wallet' => [ClaimService::METHOD_WALLET, 'auction_claim_payment_captured_409', 409],
            'approved offline' => [ClaimService::METHOD_OFFLINE, 'auction_offline_payment_admin_only_403', 403],
        ];
    }

    #[Test]
    #[DataProvider('capturedClaimsRefusedOverV6')]
    public function a_seller_cannot_un_pay_a_captured_claim_over_v6(string $method, string $identicalCode, int $status): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $claim = $this->insertClaim(auction: $auction, method: $method, status: PaymentStatus::PAID);
        $journalsBefore = $this->claimJournalCount(claim: $claim);

        $response = $this->putJson($this->url("auction/seller/products/{$auction->id}/payment-status"), ['payment_status' => PaymentStatus::UNPAID], $this->bearer($seller['token']) + ['Accept' => 'application/json']);

        $response->assertStatus($status);
        $this->assertSame($identicalCode, $response->json('identical_code'));
        $this->assertNull($response->json('content'));
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame($journalsBefore, $this->claimJournalCount(claim: $claim));
        $this->assertSame(0, $this->claimReversalCount(claim: $claim));
    }

    #[Test]
    public function a_seller_cannot_un_pay_a_gateway_claim_from_the_vendor_panel(): void
    {
        $seller = $this->seedApiSeller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $claim = $this->insertClaim(auction: $auction, method: self::GATEWAY_METHOD, status: PaymentStatus::PAID);

        $response = $this->vendorPanelUpdate(sellerId: $seller['id'], auction: $auction, paymentStatus: PaymentStatus::UNPAID);

        $response->assertOk()->assertJson(['status' => 0, 'message' => self::CAPTURED_MESSAGE]);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame(0, $this->claimReversalCount(claim: $claim));
    }

    #[Test]
    public function a_customer_cannot_un_pay_a_wallet_claim_from_the_storefront(): void
    {
        $owner = $this->customer();
        $auction = $this->claimedAuction(ownerType: OwnerType::CUSTOMER, ownerId: (int) $owner->id);
        $claim = $this->insertClaim(auction: $auction, method: ClaimService::METHOD_WALLET, status: PaymentStatus::PAID);

        $response = $this->actingAs($owner, 'customer')->postJson(route('auction.payment-status.update'), [
            'auction_product_id' => $auction->id,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        $response->assertStatus(409)->assertJson(['message' => self::CAPTURED_MESSAGE]);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
    }

    #[Test]
    public function a_seller_can_still_un_pay_a_cash_on_delivery_claim_without_a_withdraw(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $claim = $this->insertClaim(auction: $auction, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);

        $response = $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::UNPAID);

        $response->assertOk();
        $this->assertSame('auction_payment_status_updated_200', $response->json('identical_code'));
        $this->assertSame(PaymentStatus::UNPAID, $claim->fresh()->payment_status);
    }

    public static function activeWithdrawStatuses(): array
    {
        return [
            'pending' => [WithdrawStatus::PENDING],
            'approved' => [WithdrawStatus::APPROVED],
        ];
    }

    #[Test]
    #[DataProvider('activeWithdrawStatuses')]
    public function an_owner_marked_claim_cannot_be_un_paid_once_a_withdraw_is_pending_or_approved(string $withdrawStatus): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $claim = $this->insertClaim(auction: $auction, method: null, status: PaymentStatus::PAID);
        $this->insertWithdraw(auction: $auction, sellerId: $seller['id'], status: $withdrawStatus);

        $response = $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::UNPAID);

        $response->assertStatus(409);
        $this->assertSame('auction_claim_payment_withdraw_in_progress_409', $response->json('identical_code'));
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);

        $panelResponse = $this->vendorPanelUpdate(sellerId: $seller['id'], auction: $auction, paymentStatus: PaymentStatus::UNPAID);

        $panelResponse->assertOk()->assertJson(['status' => 0, 'message' => self::WITHDRAW_MESSAGE]);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
    }

    #[Test]
    public function a_denied_withdraw_does_not_block_un_paying_an_owner_marked_claim(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $claim = $this->insertClaim(auction: $auction, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);
        $this->insertWithdraw(auction: $auction, sellerId: $seller['id'], status: WithdrawStatus::DENIED_STATUS);

        $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::UNPAID)->assertOk();

        $this->assertSame(PaymentStatus::UNPAID, $claim->fresh()->payment_status);
    }

    public static function auctionsAdminDoesNotOwn(): array
    {
        return [
            'vendor auction' => [OwnerType::SELLER],
            'customer auction' => [OwnerType::CUSTOMER],
        ];
    }

    #[Test]
    #[DataProvider('auctionsAdminDoesNotOwn')]
    public function the_admin_override_refuses_an_auction_the_admin_does_not_own(string $ownerType): void
    {
        $ownerId = $ownerType === OwnerType::SELLER ? $this->seedApiSeller()['id'] : (int) $this->customer()->id;
        $auction = $this->claimedAuction(ownerType: $ownerType, ownerId: $ownerId);
        $claim = $this->insertClaim(auction: $auction, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);

        $this->adminOverride(auction: $auction, paymentStatus: PaymentStatus::UNPAID)
            ->assertOk()
            ->assertJson(['status' => 0, 'message' => self::NOT_ADMIN_MESSAGE]);

        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
    }

    public static function capturedMethods(): array
    {
        return [
            'gateway' => [self::GATEWAY_METHOD],
            'wallet' => [ClaimService::METHOD_WALLET],
            'approved offline' => [ClaimService::METHOD_OFFLINE],
        ];
    }

    #[Test]
    #[DataProvider('capturedMethods')]
    public function the_admin_override_refuses_to_un_pay_captured_money_on_an_admin_auction(string $method): void
    {
        $auction = $this->claimedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $claim = $this->insertClaim(auction: $auction, method: $method, status: PaymentStatus::PAID);
        $journalsBefore = $this->claimJournalCount(claim: $claim);

        $this->adminOverride(auction: $auction, paymentStatus: PaymentStatus::UNPAID)
            ->assertOk()
            ->assertJson(['status' => 0, 'message' => self::CAPTURED_MESSAGE]);

        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame($journalsBefore, $this->claimJournalCount(claim: $claim));
        $this->assertSame(0, $this->claimReversalCount(claim: $claim));
    }

    #[Test]
    public function the_admin_override_still_flips_a_cash_on_delivery_claim_on_an_admin_auction(): void
    {
        $auction = $this->claimedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);
        $claim = $this->insertClaim(auction: $auction, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::UNPAID);

        $this->adminOverride(auction: $auction, paymentStatus: PaymentStatus::PAID)->assertOk()->assertJson(['status' => 1]);
        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);

        $this->adminOverride(auction: $auction, paymentStatus: PaymentStatus::UNPAID)->assertOk()->assertJson(['status' => 1]);
        $this->assertSame(PaymentStatus::UNPAID, $claim->fresh()->payment_status);
    }

    #[Test]
    public function paying_an_owner_marked_claim_keeps_the_claim_total_with_shipping_and_tax(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $claim = $this->insertClaim(auction: $auction, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::UNPAID);

        $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::PAID)->assertOk();
        $this->assertSame(self::CLAIM_TOTAL, (float) $claim->fresh()->amount);

        $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::UNPAID)->assertOk();
        $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::PAID)->assertOk();

        $this->assertSame(PaymentStatus::PAID, $claim->fresh()->payment_status);
        $this->assertSame(self::CLAIM_TOTAL, (float) $claim->fresh()->amount);
    }

    #[Test]
    public function the_status_update_locks_the_auction_row_before_the_claim_and_the_withdraw(): void
    {
        $seller = $this->seedV6Seller();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id']);
        $this->insertClaim(auction: $auction, method: ClaimService::METHOD_CASH_ON_DELIVERY, status: PaymentStatus::PAID);

        $locks = $this->recordLocks(fn () => $this->v6Update(seller: $seller, auction: $auction, paymentStatus: PaymentStatus::UNPAID)->assertOk());

        $this->assertCount(3, $locks);
        $this->assertStringContainsString('from `auction_products`', $locks[0]);
        $this->assertStringContainsString('from `auction_transactions`', $locks[1]);
        $this->assertStringContainsString('from `auction_withdraws`', $locks[2]);
    }

    private function claimedAuction(string $ownerType, int $ownerId): AuctionProduct
    {
        $winner = $this->customer();

        $auctionId = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'current_highest_bid_amount' => self::WINNING_BID,
            'shipping_fee' => self::SHIPPING_FEE,
            'total_tax_amount' => self::TAX,
            'winner_user_id' => $winner->id,
        ])->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winner->id,
            'bid_amount' => self::WINNING_BID,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2)->subHour(),
            'created_at' => now()->subDays(2)->subHour(),
            'updated_at' => now()->subDays(2)->subHour(),
        ]);

        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);

        return AuctionProduct::query()->findOrFail($auctionId);
    }

    private function insertClaim(AuctionProduct $auction, ?string $method, string $status): AuctionTransaction
    {
        return AuctionTransaction::query()->create([
            'auction_product_id' => $auction->id,
            'user_id' => $auction->winner_user_id,
            'bid_id' => $auction->winning_bid_id,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => self::CLAIM_TOTAL,
            'payment_method' => $method,
            'payment_status' => $status,
        ]);
    }

    private function insertWithdraw(AuctionProduct $auction, int $sellerId, string $status): void
    {
        DB::table('auction_withdraws')->insert([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $sellerId,
            'auction_product_id' => $auction->id,
            'amount' => self::CLAIM_TOTAL,
            'commission_amount' => 0,
            'request_time' => now(),
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function v6Update(array $seller, AuctionProduct $auction, string $paymentStatus): TestResponse
    {
        return $this->putJson(
            $this->url("auction/seller/products/{$auction->id}/payment-status"),
            ['payment_status' => $paymentStatus],
            $this->bearer($seller['token']) + ['Accept' => 'application/json'],
        );
    }

    private function vendorPanelUpdate(int $sellerId, AuctionProduct $auction, string $paymentStatus): TestResponse
    {
        return $this->actingAs(Seller::query()->findOrFail($sellerId), 'seller')->postJson(
            route('vendor.auction.products.claim-payment.status'),
            ['id' => $auction->id, 'payment_status' => $paymentStatus],
        );
    }

    private function adminOverride(AuctionProduct $auction, string $paymentStatus): TestResponse
    {
        return $this->actingAs($this->superAdmin(), 'admin')->postJson(
            route('admin.auction.products.claim-payment.status'),
            ['id' => $auction->id, 'payment_status' => $paymentStatus],
        );
    }

    private function claimJournalCount(AuctionTransaction $claim): int
    {
        return DB::table('ledger_journals')->where('source_type', 'auction_transaction')->where('source_id', (string) $claim->id)->count();
    }

    private function claimReversalCount(AuctionTransaction $claim): int
    {
        return DB::table('ledger_journals')
            ->where('source_type', 'auction_transaction')
            ->where('source_id', (string) $claim->id)
            ->whereNotNull('reversal_of_id')
            ->count();
    }

    /** @return list<string> */
    private function recordLocks(callable $operation): array
    {
        $locks = [];

        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            $sql = strtolower($query->sql);

            if (str_contains($sql, 'for update')) {
                $locks[] = $sql;
            }
        });

        $operation();

        return $locks;
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Claim Status Customer',
            'f_name' => 'Claim',
            'l_name' => 'Status',
            'email' => "auction.claim.status.{$batch}@example.test",
            'phone' => '+1700400'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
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
                'name' => 'Claim Status Admin', 'email' => 'claim.status.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}
