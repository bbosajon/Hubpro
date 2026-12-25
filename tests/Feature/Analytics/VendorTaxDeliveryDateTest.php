<?php

namespace Tests\Feature\Analytics;

use App\Enums\LedgerAccount;
use App\Services\New\Analytics\Vendor\VendorTaxReportBuilder;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorTaxDeliveryDateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990370;

    private const SELLER_ID = 1;

    private const PLACED_AT = '2031-04-28 10:00:00';

    private const DELIVERED_AT = '2031-05-03 12:00:00';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals')) {
            $this->markTestSkipped('The test database has no ledger tables yet.');
        }

        config(['ledger.live_posting' => false, 'ledger.enabled' => true]);
    }

    public function test_tax_counts_in_the_period_the_order_was_delivered_not_placed(): void
    {
        $this->createOrderPlacedInAprilAndDeliveredInMay();

        $delivered = app(VendorTaxReportBuilder::class)->deliveredTax(sellerId: self::SELLER_ID, period: $this->period(), module: null);

        $this->assertEquals(12.5, array_column($delivered['current'], 'tax', 'order_id')[self::ORDER_ID] ?? null);
        $this->assertSame(self::DELIVERED_AT, array_column($delivered['current'], 'counted_at', 'order_id')[self::ORDER_ID]);
        $this->assertArrayNotHasKey(self::ORDER_ID, array_column($delivered['previous'], 'tax', 'order_id'));
    }

    private function createOrderPlacedInAprilAndDeliveredInMay(): void
    {
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 0, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller', 'order_type' => 'default_type',
            'order_amount' => 262.5, 'total_tax_amount' => 12.5, 'discount_amount' => 0, 'shipping_cost' => 0, 'refer_and_earn_discount' => 0,
            'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery',
            'created_at' => self::PLACED_AT, 'updated_at' => self::DELIVERED_AT,
        ]);
        $lineId = (int) DB::table('order_details')->insertGetId([
            'order_id' => self::ORDER_ID, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => 250, 'tax' => 12.5, 'tax_model' => 'exclude',
            'discount' => 0, 'created_at' => self::PLACED_AT, 'updated_at' => self::PLACED_AT,
        ]);
        DB::table('order_taxes')->insert([
            'order_id' => self::ORDER_ID, 'seller_id' => self::SELLER_ID, 'seller_type' => 'vendor', 'tax_for' => 'tax_for_orders', 'order_type' => 'order', 'tax_on' => 'basic',
            'tax_name' => 'VAT', 'tax_rate' => 5, 'tax_amount' => 12.5, 'tax_type' => 'product_wise', 'tax_id' => 1, 'system_tax_setup_id' => 1,
            'created_at' => self::PLACED_AT, 'updated_at' => self::PLACED_AT,
        ]);

        $result = app(LedgerPostingService::class)->postOrderDelivered(order: [
            'id' => self::ORDER_ID, 'seller_is' => 'seller', 'seller_id' => self::SELLER_ID, 'business_module' => 'retail', 'payment_method' => 'cash_on_delivery',
            'order_amount' => '262.5', 'delivered_at' => self::DELIVERED_AT,
            'goods_lines' => [['amount' => '250', 'reference' => ['order_detail', $lineId]]],
            'coupon_amount' => '0', 'coupon_bearer' => 'inhouse', 'coupon_is_free_delivery' => false, 'referral_bearer' => 'admin',
            'commission' => '0', 'tax' => '12.5', 'owner_discount' => '0', 'shipping_cost' => '0', 'is_shipping_free' => false, 'extra_discount' => '0',
            'free_delivery_bearer' => 'admin', 'shipping_responsibility' => 'inhouse_shipping', 'referral_discount' => '0',
            'collector_account' => LedgerAccount::CASH_HELD_BY_VENDORS, 'collector_party' => [LedgerAccount::PARTY_SELLER, self::SELLER_ID],
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }

    private function period(): array
    {
        return [
            'start' => Carbon::parse('2031-05-01'),
            'end' => Carbon::parse('2031-05-31')->endOfDay(),
            'previous_start' => Carbon::parse('2031-04-01'),
            'previous_end' => Carbon::parse('2031-04-30')->endOfDay(),
        ];
    }
}
