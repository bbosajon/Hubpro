<?php

namespace Tests\Feature\Auction;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Utils\AuctionCheckoutManager;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class ParticipationBoardClaimTaxTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    #[Test]
    public function the_won_tab_carries_the_tax_the_claim_will_charge_and_the_claimed_tab_the_tax_it_charged(): void
    {
        if (! addon_published_status('TaxModule')) {
            $this->markTestSkipped('TaxModule is not published.');
        }

        $this->pinAuctionOrderWiseTax(rate: 10);
        $customerId = $this->actingAsApiCustomer();
        $otherCustomerId = $customerId + 9999;
        $won = $this->seedEndedAuction(winnerId: $customerId);
        $claimed = $this->seedEndedAuction(winnerId: $customerId, overrides: ['auction_current_status' => AuctionStatus::PURCHASE_COMPLETE, 'total_tax_amount' => 4.25]);
        $lost = $this->seedEndedAuction(winnerId: $otherCustomerId);
        $wonBidId = $this->seedBid(auctionId: $won->id, userId: $customerId, amount: 120);
        $claimedBidId = $this->seedBid(auctionId: $claimed->id, userId: $customerId, amount: 90);
        $this->seedBid(auctionId: $lost->id, userId: $customerId, amount: 110);
        $this->seedBid(auctionId: $lost->id, userId: $otherCustomerId, amount: 130);
        DB::table('auction_products')->where('id', $won->id)->update(['winning_bid_id' => $wonBidId]);
        DB::table('auction_products')->where('id', $claimed->id)->update(['winning_bid_id' => $claimedBidId]);
        DB::table('auction_transactions')->insert([
            'auction_product_id' => $claimed->id,
            'user_id' => $customerId,
            'bid_id' => $claimedBidId,
            'type' => 'auction_payment',
            'amount' => 97.25,
            'payment_method' => 'wallet',
            'payment_status' => 'paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $data = $this->apiGet('auction/products/my-bids?status=all&limit=10&offset=1')->assertOk()->json('content.data');
        $rows = collect($data)->keyBy('id');
        $chargedTax = (float) AuctionCheckoutManager::processAuctionClaimGenerateData(
            auction: AuctionProduct::query()->with(['taxVats.tax', 'category.taxVats.tax'])->find($won->id),
            bid: AuctionBid::query()->find($wonBidId),
        )['total_tax_amount'];

        $this->assertTrue(array_is_list($data));
        $this->assertGreaterThan(0, $chargedTax);
        $this->assertSame('won', $rows[$won->id]['my_auction_status']);
        $this->assertEqualsWithDelta($chargedTax, $rows[$won->id]['total_tax_amount'], 0.0001);
        $this->assertSame('claimed', $rows[$claimed->id]['my_auction_status']);
        $this->assertEqualsWithDelta(4.25, $rows[$claimed->id]['total_tax_amount'], 0.0001);
        $this->assertNull($rows[$lost->id]['total_tax_amount']);
        $this->assertSame(
            array_keys($rows[$won->id]),
            array_keys($rows[$lost->id]),
            'every board row carries the same keys',
        );
    }

    private function pinAuctionOrderWiseTax(float $rate): void
    {
        SystemTaxSetup::query()->where('business_module', BusinessModule::AUCTION)->delete();
        Tax::query()->where('business_module', BusinessModule::AUCTION)->update(['is_default' => 0]);

        $tax = Tax::query()->create([
            'name' => 'Board VAT',
            'tax_rate' => $rate,
            'is_default' => 1,
            'is_active' => 1,
            'business_module' => BusinessModule::AUCTION,
        ]);

        SystemTaxSetup::query()->create([
            'tax_type' => 'order_wise',
            'country_code' => null,
            'tax_payer' => SystemTaxSetupService::TAX_PAYER_VENDOR,
            'business_module' => BusinessModule::AUCTION,
            'is_default' => 1,
            'is_active' => 1,
            'is_included' => 0,
            'tax_ids' => [(string) $tax->id],
        ]);

        AppCache::forgetAll();
        RequestMemo::flush();
    }

    private function seedEndedAuction(int $winnerId, array $overrides = []): object
    {
        return $this->seedAuction(array_merge([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subHour(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'winner_user_id' => $winnerId,
            'shipping_fee' => 3,
        ], $overrides));
    }

    private function seedBid(int $auctionId, int $userId, float $amount): int
    {
        return (int) DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => $amount,
            'is_auto_bid' => 0,
            'is_withdraw_bid' => 0,
            'is_rollback_bid' => 0,
            'bid_time' => now()->subHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
