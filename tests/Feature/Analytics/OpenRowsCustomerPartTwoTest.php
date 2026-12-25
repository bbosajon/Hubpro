<?php

namespace Tests\Feature\Analytics;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class OpenRowsCustomerPartTwoTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const PERIOD = ['period' => 'custom_date', 'from' => '2031-05-01', 'to' => '2031-05-31'];

    private const IN_PERIOD = '2031-05-10 10:00:00';

    private const PREVIOUS_PERIOD = '2031-04-10 10:00:00';

    private const OWNER_ID = 990791;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function top_customers_by_spend_keeps_the_spend_figure_on_small_screens(): void
    {
        $this->signInAdmin();

        $this->get(route('admin.analytics.customer-report', ['ranking' => 'sales']))->assertOk()->assertSee('bo-customer-ranks--by-spend', false);
        $this->get(route('admin.analytics.customer-report', ['ranking' => 'quantity']))->assertOk()->assertDontSee('bo-customer-ranks--by-spend', false);

        $css = file_get_contents(public_path('assets/back-end/css/admin/analytics.css'));
        $this->assertStringContainsString('.bo-customer-ranks--by-spend .bo-customer-rank > span:last-child { display: inline;', $css);
    }

    #[Test]
    public function the_order_activity_chart_caps_its_bar_width(): void
    {
        $this->signInAdmin();

        $chart = $this->get(route('admin.analytics.customer-report'))->assertOk()->viewData('orderActivity')['chart'];

        $this->assertSame('bar', $chart['type']);
        $this->assertSame(48, $chart['maxColumnWidth']);
    }

    #[Test]
    public function other_modules_keep_the_order_status_filter(): void
    {
        $this->signInAdmin();

        $response = $this->get(route('admin.analytics.customer-report', ['status' => 'delivered']))->assertOk();

        $this->assertTrue($response->viewData('hasStatusFilter'));
        $this->assertSame('delivered', $response->viewData('orderStatus'));
        $response->assertSee('aria-label="Order status"', false);
    }

    #[Test]
    public function auction_hides_the_status_filter_and_counts_won_auctions_by_sale_date(): void
    {
        $this->requireAuction();
        $this->signInAdmin();
        Carbon::setTestNow('2031-06-15 12:00:00');
        $this->payment(auctionId: $this->soldAuction(createdAt: self::PREVIOUS_PERIOD), paidAt: self::IN_PERIOD);
        $this->payment(auctionId: $this->soldAuction(createdAt: self::IN_PERIOD), paidAt: self::IN_PERIOD);
        $this->payment(auctionId: $this->soldAuction(createdAt: self::PREVIOUS_PERIOD), paidAt: self::PREVIOUS_PERIOD);

        $response = $this->get(route('admin.analytics.customer-report', self::PERIOD + ['business_module' => 'auction', 'status' => 'delivered']))->assertOk();
        $activity = $response->viewData('orderActivity');

        $this->assertFalse($response->viewData('hasStatusFilter'));
        $this->assertNull($response->viewData('orderStatus'));
        $response->assertDontSee('aria-label="Order status"', false);
        $this->assertSame('Won auctions', $response->viewData('orderStatusLabel'));
        $this->assertSame('2', $activity['total']);
        $this->assertSame('1', $activity['previous_total']);
        $this->assertSame(2, array_sum($activity['chart']['bars'][0]['data']));
    }

    private function requireAuction(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $this->pinBusinessSettings(['auction_feature_status' => 1, 'active_auction_for_vendor' => 1]);
        Cache::flush();
    }

    private function soldAuction(string $createdAt): int
    {
        $auctionId = DB::table('auction_products')->insertGetId([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => self::OWNER_ID,
            'name' => 'Customer report auction',
            'slug' => 'customer-report-'.uniqid(),
            'category_id' => 1,
            'item_condition' => 'new',
            'product_type' => 'physical',
            'status' => 1,
            'approval_status' => ApprovalStatus::APPROVED,
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'admin_commission' => 0,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
        $bidId = DB::table('auction_bids')->insertGetId(['auction_product_id' => $auctionId, 'user_id' => 1, 'bid_amount' => 100, 'bid_time' => $createdAt, 'created_at' => $createdAt, 'updated_at' => $createdAt]);
        DB::table('auction_products')->where('id', $auctionId)->update(['winner_user_id' => 1, 'winning_bid_id' => $bidId]);

        return $auctionId;
    }

    private function payment(int $auctionId, string $paidAt): void
    {
        DB::table('auction_transactions')->insert([
            'transaction_id' => 'customer-report-'.uniqid(),
            'auction_product_id' => $auctionId,
            'user_id' => 1,
            'type' => TransactionType::AUCTION_PAYMENT,
            'amount' => 100,
            'currency_code' => 'USD',
            'payment_status' => PaymentStatus::PAID,
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);
    }

    private function signInAdmin(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        $this->withSession(['local' => 'en']);
    }
}
