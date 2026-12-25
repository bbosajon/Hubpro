<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Events\AuctionWalletCreditRequestedEvent;
use Modules\Auction\app\Services\New\Claim\ClaimService;
use Modules\Auction\app\Services\New\VendorWalletStatsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class VendorWalletStatsTest extends ContractTestCase
{
    use PinsBusinessSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const WINNING_BID = 100.0;

    private const COMMISSION = 10.0;

    private static int $vendorBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pinBusinessSettings(['auction_feature_status' => 1, 'active_auction_for_vendor' => 1]);
    }

    public static function claimMethods(): array
    {
        return [
            'gateway' => ['stripe', self::WINNING_BID],
            'wallet' => [ClaimService::METHOD_WALLET, self::WINNING_BID],
            'approved offline' => [ClaimService::METHOD_OFFLINE, self::WINNING_BID],
            'cash on delivery' => [ClaimService::METHOD_CASH_ON_DELIVERY, 0.0],
            'no method' => [null, 0.0],
            'empty method' => ['', 0.0],
        ];
    }

    #[Test]
    #[DataProvider('claimMethods')]
    public function the_auction_balance_holds_only_delivered_sales_the_platform_collected_and_the_commission_is_due_either_way(?string $paymentMethod, float $expectedBalance): void
    {
        $vendorId = 990000 + ++self::$vendorBatch;
        $auctionId = $this->deliveredAuctionWithPaidClaim(vendorId: $vendorId, paymentMethod: $paymentMethod);

        event(new AuctionWalletCreditRequestedEvent(auctionProductId: $auctionId));
        $stats = app(VendorWalletStatsService::class)->getStats(vendorId: $vendorId);

        $this->assertEqualsWithDelta($expectedBalance, (float) $stats['auction_balance'], 0.0001);
        $this->assertEqualsWithDelta(self::COMMISSION, (float) $stats['auction_commission_due'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $stats['auction_withdrawable_balance'], 0.0001);
    }

    private function deliveredAuctionWithPaidClaim(int $vendorId, ?string $paymentMethod): int
    {
        $winnerId = DB::table('users')->insertGetId([
            'name' => 'Wallet Stats Customer',
            'email' => "auction.wallet.stats.{$vendorId}@example.test",
            'phone' => '+1700800'.str_pad((string) self::$vendorBatch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $auctionId = $this->seedAuction([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $vendorId,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::DELIVERED,
            'delivery_status' => DeliveryStatus::DELIVERED,
            'current_highest_bid_amount' => self::WINNING_BID,
            'admin_commission' => self::COMMISSION,
            'admin_commission_given' => 0,
            'total_tax_amount' => 0,
            'winner_user_id' => $winnerId,
        ])->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winnerId,
            'bid_amount' => self::WINNING_BID,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2)->subHour(),
            'created_at' => now()->subDays(2)->subHour(),
            'updated_at' => now()->subDays(2)->subHour(),
        ]);

        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);

        DB::table('auction_transactions')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $winnerId,
            'bid_id' => $bidId,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => self::WINNING_BID,
            'payment_method' => $paymentMethod,
            'payment_status' => PaymentStatus::PAID,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $auctionId;
    }
}
