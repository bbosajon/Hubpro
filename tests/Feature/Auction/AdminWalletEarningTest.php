<?php

namespace Tests\Feature\Auction;

use App\Services\Cache\AppCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Services\New\DashboardService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class AdminWalletEarningTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const WALLET_PAID_BID = 130;

    private const UNPAID_COD_BID = 70;

    #[Test]
    public function an_in_house_auction_counts_as_earned_once_its_claim_is_paid_whatever_its_delivery_status(): void
    {
        $before = $this->walletStats();

        $this->claimedAuction(bidAmount: self::WALLET_PAID_BID, deliveryStatus: null, claimStatus: PaymentStatus::PAID, claimMethod: 'wallet');
        $this->claimedAuction(bidAmount: self::UNPAID_COD_BID, deliveryStatus: DeliveryStatus::READY_TO_DELIVERY, claimStatus: PaymentStatus::UNPAID, claimMethod: 'cash_on_delivery');

        $after = $this->walletStats();

        $this->assertEqualsWithDelta(self::WALLET_PAID_BID, $after['auction_inhouse_earning'] - $before['auction_inhouse_earning'], 0.0001);
        $this->assertEqualsWithDelta(self::UNPAID_COD_BID, $after['auction_total_pending_amount'] - $before['auction_total_pending_amount'], 0.0001);
    }

    private function walletStats(): array
    {
        AppCache::forgetAll();

        return app(DashboardService::class)->getCachedAdminWalletStats();
    }

    private function claimedAuction(float $bidAmount, ?string $deliveryStatus, string $claimStatus, string $claimMethod): void
    {
        $winnerId = (int) DB::table('users')->insertGetId([
            'f_name' => 'Wallet',
            'l_name' => 'Earning',
            'email' => 'auction-wallet-earning-'.Str::random(10).'@example.test',
            'phone' => '+88017'.random_int(10000000, 99999999),
            'password' => bcrypt('unused'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $auctionId = $this->seedAuction([
            'owner_type' => OwnerType::ADMIN,
            'owner_id' => 1,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => $deliveryStatus,
            'winner_user_id' => $winnerId,
        ])->id;

        $bidId = DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $winnerId,
            'bid_amount' => $bidAmount,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2),
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        AuctionProduct::query()->whereKey($auctionId)->update(['winning_bid_id' => $bidId]);

        AuctionTransaction::query()->create([
            'auction_product_id' => $auctionId,
            'user_id' => $winnerId,
            'bid_id' => $bidId,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => $bidAmount,
            'payment_method' => $claimMethod,
            'payment_status' => $claimStatus,
        ]);
    }
}
