<?php

namespace Tests\Feature\Auction;

use App\Models\Seller;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Passport;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class WalletBalanceDueTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionClaimPaymentVerifiedEvent::class, AuctionDeliveryStatusChangedEvent::class]);
        $this->putAuctionSetting('active_auction_for_vendor', 1);
    }

    #[Test]
    public function the_vendor_panel_pays_part_of_the_due_with_the_whole_withdrawable_balance(): void
    {
        $seller = $this->seedV6Seller();
        $sellerId = (int) $seller['id'];
        $auctionId = $this->deliveredCashOnDeliveryAuction(ownerId: $sellerId, commission: 50);
        $this->setVendorWallet(sellerId: $sellerId, withdrawable: 30);

        $this->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->post(route('vendor.auction.wallet.pay-due'), ['payment_method' => CommissionService::METHOD_WALLET])
            ->assertRedirect();

        $this->assertVendorWallet(sellerId: $sellerId, withdrawable: 0.0, commissionGiven: 30.0);
        $this->assertSame(20.0, $this->due(sellerId: $sellerId));

        $allocation = DB::table('auction_commission_payments')->where('auction_product_id', $auctionId)->sole();
        $this->assertSame(CommissionService::METHOD_WALLET, $allocation->payment_method);
        $this->assertSame(CommissionPaymentStatus::PAID, $allocation->payment_status);
        $this->assertSame(30.0, (float) $allocation->amount);
        $this->assertSame(1, DB::table('ledger_journals')->where('idempotency_key', 'auction_commission:'.$allocation->id)->count());
    }

    #[Test]
    public function the_vendor_api_pays_only_the_due_when_the_balance_is_larger(): void
    {
        $seller = $this->seedV6Seller();
        $sellerId = (int) $seller['id'];
        $this->deliveredCashOnDeliveryAuction(ownerId: $sellerId, commission: 50);
        $this->setVendorWallet(sellerId: $sellerId, withdrawable: 80);

        $response = $this->postJson($this->url('auction/seller/wallet/pay-due'), ['payment_method' => CommissionService::METHOD_WALLET], $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('auction_wallet_due_paid_from_balance_200', $response->json('identical_code'));
        $this->assertEquals(50, $response->json('content.data.amount_paid'));
        $this->assertEquals(0, $response->json('content.data.remaining_due'));
        $this->assertVendorWallet(sellerId: $sellerId, withdrawable: 30.0, commissionGiven: 50.0);
        $this->assertSame(0.0, $this->due(sellerId: $sellerId));
    }

    #[Test]
    public function an_empty_withdrawable_balance_pays_nothing(): void
    {
        $seller = $this->seedV6Seller();
        $sellerId = (int) $seller['id'];
        $this->deliveredCashOnDeliveryAuction(ownerId: $sellerId, commission: 50);
        $this->setVendorWallet(sellerId: $sellerId, withdrawable: 0);

        $this->postJson($this->url('auction/seller/wallet/pay-due'), ['payment_method' => CommissionService::METHOD_WALLET], $this->bearer($seller['token']))
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'auction_wallet_insufficient_balance_422');

        $this->assertSame(50.0, $this->due(sellerId: $sellerId));
        $this->assertSame(0, DB::table('auction_commission_payments')->where(['owner_type' => OwnerType::SELLER, 'owner_id' => $sellerId])->count());
    }

    #[Test]
    public function a_customer_cannot_choose_the_vendor_withdrawable_balance(): void
    {
        $customer = $this->customer();
        Passport::actingAs($customer, [], 'api');

        $this->postJson($this->url('auction/wallet/pay-due'), ['payment_method' => CommissionService::METHOD_WALLET])
            ->assertStatus(422);
    }

    private function setVendorWallet(int $sellerId, float $withdrawable): void
    {
        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $sellerId], ['total_earning' => $withdrawable, 'commission_given' => 0]);
    }

    private function assertVendorWallet(int $sellerId, float $withdrawable, float $commissionGiven): void
    {
        $wallet = DB::table('seller_wallets')->where('seller_id', $sellerId)->sole();
        $this->assertSame($withdrawable, (float) $wallet->total_earning);
        $this->assertSame($commissionGiven, (float) $wallet->commission_given);
    }

    private function due(int $sellerId): float
    {
        return (float) app(ProductService::class)->getOwnerCommissionTotals(ownerType: OwnerType::SELLER, ownerId: $sellerId)['due'];
    }

    private function deliveredCashOnDeliveryAuction(int $ownerId, float $commission): int
    {
        $winner = $this->customer();
        $auctionId = $this->seedAuction([
            'owner_type' => OwnerType::SELLER,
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

        $this->assertSame(ProductService::OUTCOME_OK, app(ProductService::class)->updateDeliveryStatus(
            params: ['id' => $auctionId, 'owner_type' => OwnerType::SELLER, 'owner_id' => $ownerId],
            deliveryStatus: DeliveryStatus::DELIVERED,
            enforceTransitions: false,
        ));

        return $auctionId;
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Balance Due Customer',
            'f_name' => 'Balance',
            'l_name' => 'Customer',
            'email' => "auction.balance.due.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700810'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
