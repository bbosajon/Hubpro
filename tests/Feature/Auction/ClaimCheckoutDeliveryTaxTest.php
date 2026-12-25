<?php

namespace Tests\Feature\Auction;

use App\Enums\BusinessModule;
use App\Models\User;
use App\View\Composers\WebConfigComposer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Modules\Auction\app\Enums\AuctionStatus;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\PinsDeliveryChargeTax;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class ClaimCheckoutDeliveryTaxTest extends ContractTestCase
{
    use PinsDeliveryChargeTax;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const BID_AMOUNT = 100;

    private const SHIPPING_FEE = 25;

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        parent::setUp();

        View::composer('*', WebConfigComposer::class);
    }

    #[Test]
    public function the_claim_checkout_shows_the_delivery_charge_tax_on_its_own_row_in_both_themes(): void
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::AUCTION, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $customerId = $this->actingAsApiCustomer();
        $auctionId = $this->seedWonAuction(customerId: $customerId, shippingFee: self::SHIPPING_FEE);

        $response = $this->actingAs(User::query()->findOrFail($customerId), 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.claim.checkout', ['auctionProductId' => $auctionId]))
            ->assertOk();

        $viewData = $response->getOriginalContent()->getData();

        $this->assertEqualsWithDelta(15.0, $viewData['claimTaxAmounts']['bid_tax'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $viewData['claimTaxAmounts']['shipping_tax'], 0.0001);
        $this->assertEqualsWithDelta(self::BID_AMOUNT + self::SHIPPING_FEE + 17.0, $viewData['totalPayable'], 0.0001);

        foreach (['default', 'theme_aster'] as $theme) {
            $html = view('auction::themes.'.$theme.'.web-views.product.details._claim-checkout', $viewData)->render();

            $this->assertStringContainsString('Tax on shipping', $html, $theme);
            $this->assertStringContainsString(webCurrencyConverter(amount: 15.0), $html, $theme);
            $this->assertStringContainsString(webCurrencyConverter(amount: 2.0), $html, $theme);
            $this->assertStringContainsString(webCurrencyConverter(amount: self::BID_AMOUNT + self::SHIPPING_FEE + 17.0), $html, $theme);
        }
    }

    #[Test]
    public function the_claim_checkout_hides_the_delivery_charge_tax_row_without_a_shipping_fee(): void
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::AUCTION, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $customerId = $this->actingAsApiCustomer();
        $auctionId = $this->seedWonAuction(customerId: $customerId, shippingFee: 0);

        $response = $this->actingAs(User::query()->findOrFail($customerId), 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.claim.checkout', ['auctionProductId' => $auctionId]))
            ->assertOk();

        $viewData = $response->getOriginalContent()->getData();

        $this->assertEqualsWithDelta(0.0, $viewData['claimTaxAmounts']['shipping_tax'], 0.0001);

        foreach (['default', 'theme_aster'] as $theme) {
            $html = view('auction::themes.'.$theme.'.web-views.product.details._claim-checkout', $viewData)->render();

            $this->assertStringNotContainsString('Tax on shipping', $html, $theme);
            $this->assertStringContainsString(webCurrencyConverter(amount: 15.0), $html, $theme);
        }
    }

    #[Test]
    public function the_v6_claim_figures_carry_the_delivery_charge_tax_beside_the_total_tax(): void
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::AUCTION, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $customerId = $this->actingAsApiCustomer();
        $auctionId = $this->seedWonAuction(customerId: $customerId, shippingFee: self::SHIPPING_FEE);
        $slug = (string) DB::table('auction_products')->where('id', $auctionId)->value('slug');

        $row = collect($this->apiGet('auction/products/my-bids?status=all&limit=10&offset=1')->assertOk()->json('content.data'))
            ->firstWhere('id', $auctionId);

        $this->assertSame('won', $row['my_auction_status']);
        $this->assertEqualsWithDelta(17.0, $row['total_tax_amount'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $row['shipping_tax_amount'], 0.0001);

        $detail = $this->apiGet('auction/products/'.$slug.'?view=participation')->assertOk()->json('content.data');

        $this->assertEqualsWithDelta(17.0, $detail['total_tax_amount'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $detail['shipping_tax_amount'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $detail['billing_info']['shipping_tax_amount'], 0.0001);
    }

    private function seedWonAuction(int $customerId, float $shippingFee): int
    {
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subHour(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'winner_user_id' => $customerId,
            'shipping_fee' => $shippingFee,
        ]);

        $bidId = (int) DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auction->id,
            'user_id' => $customerId,
            'bid_amount' => self::BID_AMOUNT,
            'is_auto_bid' => 0,
            'is_withdraw_bid' => 0,
            'is_rollback_bid' => 0,
            'bid_time' => now()->subHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('auction_products')->where('id', $auction->id)->update([
            'winning_bid_id' => $bidId,
            'current_highest_bid_amount' => self::BID_AMOUNT,
        ]);

        return (int) $auction->id;
    }
}
