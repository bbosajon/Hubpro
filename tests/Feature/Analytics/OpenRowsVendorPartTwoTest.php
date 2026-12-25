<?php

namespace Tests\Feature\Analytics;

use App\Models\Seller;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorStockHealthBuilder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class OpenRowsVendorPartTwoTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    #[Test]
    public function the_wishlist_trend_follows_the_selected_dates(): void
    {
        $this->signInVendor();

        $today = $this->get(route('vendor.analytics.products', ['period' => 'today', 'business_module' => 'retail']))->assertOk()->viewData('wishlist');
        $month = $this->get(route('vendor.analytics.products', ['period' => 'last_30_days', 'business_module' => 'retail']))->assertOk()->viewData('wishlist');

        $this->assertTrue($today['follows_dates']);
        $this->assertCount(24, $today['chart']['labels']);
        $this->assertSame((int) str_replace(',', '', $today['total']), array_sum($today['chart']['series']['wishlist']['current']));
        $this->assertLessThanOrEqual(31, count($month['chart']['labels']));
        $this->assertSame((int) str_replace(',', '', $month['total']), array_sum($month['chart']['series']['wishlist']['current']));
    }

    #[Test]
    public function products_requiring_attention_lists_low_and_out_of_stock_products_fewest_units_first(): void
    {
        $seller = $this->signInVendor();

        $response = $this->withSession(['local' => 'en'])->get(route('vendor.analytics.stock-health'))->assertOk();
        $cards = $response->viewData('attention');
        $stockLimit = app(VendorStockHealthBuilder::class)->stockLimit(sellerId: $seller->id);
        $expected = app(ProductAnalyticsService::class)->getStockAttentionProducts(stockLimit: $stockLimit, limit: 9, sellerId: $seller->id);

        $response->assertSee('Products requiring attention');
        $response->assertDontSee('Restock first');
        $this->assertLessThanOrEqual(9, count($cards));
        $this->assertSame($expected->pluck('name')->all(), array_column($cards, 'name'));

        foreach ($cards as $card) {
            $this->assertContains($card['band'], [ProductAnalyticsService::STOCK_BAND_LOW, ProductAnalyticsService::STOCK_BAND_OUT]);
        }

        $units = $expected->pluck('current_stock')->map(fn (mixed $stock): int => (int) $stock)->all();
        $sorted = $units;
        sort($sorted);
        $this->assertSame($sorted, $units);
    }

    #[Test]
    public function my_promotions_offers_no_auction_module(): void
    {
        $this->signInVendor();

        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.promotions', ['period' => 'this_year']))
            ->assertOk()
            ->assertDontSee('value="auction"', false);
        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.promotions', ['period' => 'this_year', 'business_module' => 'auction']))
            ->assertRedirect();
        $this->withSession(['local' => 'en'])->get(route('vendor.analytics.promotions', ['period' => 'this_year', 'business_module' => 'wholesale']))
            ->assertOk();
    }

    #[Test]
    public function my_promotions_tables_read_as_agreed(): void
    {
        $this->signInVendor();

        $response = $this->get(route('vendor.analytics.promotions', ['period' => 'this_year']))->assertOk();
        $deals = $response->viewData('deals');

        $response->assertSee('Admin deals and clearance sales that include your products');
        $response->assertSee('Orders placed before 16.7 are not linked to a deal.');
        $response->assertDontSee('Average discount');

        for ($index = 1; $index < count($deals); $index++) {
            $this->assertGreaterThanOrEqual($deals[$index]['sales_amount'], $deals[$index - 1]['sales_amount']);
        }

        foreach ($deals as $deal) {
            $this->assertTrue($deal['sales_per_discount'] === '—' || str_contains($deal['sales_per_discount'], 'per'));
        }

        $campaigns = $response->viewData('campaigns');

        if ($campaigns !== null) {
            $response->assertSee('Wholesale campaigns you were invited to, and how your products sold in them');
            $this->assertArrayNotHasKey('average_discount', $campaigns['rows'][0] ?? []);
        }
    }

    #[Test]
    public function the_tax_report_subtitle_follows_the_module(): void
    {
        $this->signInVendor();

        $this->assertSame('Tax on your delivered wholesale orders', $this->get(route('vendor.analytics.tax', ['business_module' => 'wholesale']))->assertOk()->viewData('pageSubtitle'));
        $this->assertContains($this->get(route('vendor.analytics.tax', ['business_module' => 'retail']))->assertOk()->viewData('pageSubtitle'), ['Tax on your delivered retail orders', 'Tax on your delivered retail orders and POS sales']);
        $this->assertContains($this->get(route('vendor.analytics.tax'))->assertOk()->viewData('pageSubtitle'), ['Tax on your delivered orders across modules', 'Tax on your delivered orders and POS sales across modules']);
    }

    private function signInVendor(): Seller
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $this->actingAs($seller, 'seller');
        $this->withSession(['local' => 'en']);

        return $seller;
    }
}
