<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerAccount;
use App\Models\Admin;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\RefundRequestService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class EarningsTrendRefundTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990917;

    private const DAY = '2031-07-15';

    private array $lineIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals')) {
            $this->markTestSkipped('The test database has no ledger tables yet.');
        }

        config(['ledger.live_posting' => false, 'ledger.enabled' => true]);
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        session(['local' => 'en']);
        app()->setLocale('en');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function the_earnings_trend_adds_up_to_its_cards_after_an_order_and_a_refund(): void
    {
        Carbon::setTestNow(self::DAY.' 10:30:00');
        $this->deliverInhouseOrder();

        $afterDelivery = $this->earnings();
        $this->assertSame(400.0, $this->lineTotal(trend: $afterDelivery['trend'], line: 1));
        $this->assertSame(400.0, $this->cardAmount(summary: $afterDelivery['summary'], index: 1));

        Carbon::setTestNow(self::DAY.' 11:30:00');
        $this->approveRefund(lineIndex: 1, amount: 300);
        Carbon::setTestNow(self::DAY.' 18:00:00');

        $afterRefund = $this->earnings();
        $adminLine = $afterRefund['trend']['lines'][1]['data'];

        $this->assertSame(100.0, $this->cardAmount(summary: $afterRefund['summary'], index: 1));
        $this->assertSame(100.0, $this->lineTotal(trend: $afterRefund['trend'], line: 1));
        $this->assertSame($this->cardAmount(summary: $afterRefund['summary'], index: 0), $this->lineTotal(trend: $afterRefund['trend'], line: 0));
        $this->assertSame(400.0, $adminLine[10]);
        $this->assertSame(-300.0, $adminLine[11]);
    }

    private function earnings(): array
    {
        $response = $this->withSession(['local' => 'en'])
            ->get(route('admin.analytics.earnings-overview', ['period' => AnalyticsPeriod::CUSTOM, 'from' => self::DAY, 'to' => self::DAY, 'interval' => AnalyticsPeriod::INTERVAL_HOURLY]))
            ->assertOk();

        return ['trend' => $response->viewData('trend'), 'summary' => $response->viewData('summary')];
    }

    private function lineTotal(array $trend, int $line): float
    {
        return round(array_sum($trend['lines'][$line]['data']), 2);
    }

    private function cardAmount(array $summary, int $index): float
    {
        return (float) preg_replace('/[^0-9.\-]/', '', $summary[$index]['title']);
    }

    private function deliverInhouseOrder(): void
    {
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 1, 'seller_is' => 'admin', 'order_amount' => 400,
            'discount_amount' => 0, 'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([[1, 100], [2, 300]] as [$productId, $price]) {
            $this->lineIds[] = (int) DB::table('order_details')->insertGetId(['order_id' => self::ORDER_ID, 'product_id' => $productId, 'seller_id' => 1, 'qty' => 1, 'price' => $price, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }

        $result = app(LedgerPostingService::class)->postOrderDelivered(order: [
            'id' => self::ORDER_ID, 'seller_is' => 'admin', 'seller_id' => 1, 'business_module' => 'retail', 'payment_method' => 'cash_on_delivery',
            'order_amount' => '400', 'delivered_at' => now()->toDateTimeString(),
            'goods_lines' => [['amount' => '100', 'reference' => ['order_detail', $this->lineIds[0]]], ['amount' => '300', 'reference' => ['order_detail', $this->lineIds[1]]]],
            'coupon_amount' => '0', 'coupon_bearer' => 'inhouse', 'coupon_is_free_delivery' => false, 'referral_bearer' => 'admin',
            'commission' => '0', 'tax' => '0', 'owner_discount' => '0', 'shipping_cost' => '0', 'is_shipping_free' => false, 'extra_discount' => '0',
            'free_delivery_bearer' => 'admin', 'shipping_responsibility' => 'inhouse_shipping', 'referral_discount' => '0',
            'collector_account' => LedgerAccount::BANK, 'collector_party' => null,
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }

    private function approveRefund(int $lineIndex, float $amount): void
    {
        $refundId = (int) DB::table('refund_requests')->insertGetId([
            'order_details_id' => $this->lineIds[$lineIndex], 'customer_id' => 1, 'status' => RefundRequestService::STATUS_APPROVED, 'amount' => $amount,
            'product_id' => $lineIndex + 1, 'order_id' => self::ORDER_ID, 'refund_reason' => 'Damaged', 'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $refund = app(RefundRequestService::class)->findForLedger(id: $refundId);
        $entries = app(RefundRequestLedgerObserver::class)->recordRefundApproval(refund: $refund, origin: LedgerPostingService::ORIGIN_LIVE);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $entries[0]['result'] ?? null, json_encode($entries));
    }
}
