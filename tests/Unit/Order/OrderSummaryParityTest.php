<?php

namespace Tests\Unit\Order;

use App\Http\Controllers\Web\v6\TrackOrderController;
use App\Http\Resources\V6\Vendor\OrderResource;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Utils\OrderManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class OrderSummaryParityTest extends TestCase
{
    #[Test]
    public function the_tracking_total_takes_off_the_referral_discount_like_order_details(): void
    {
        $order = $this->order(['refer_and_earn_discount' => 5]);

        $totals = $this->trackingTotals(order: $order);

        $this->assertEqualsWithDelta(93.0, $totals['total_amount'], 0.000001);
        $this->assertEqualsWithDelta(5.0, $totals['refer_and_earn_discount'], 0.000001);
        $this->assertTrue($totals['shows_referral_discount']);
        $this->assertEqualsWithDelta($this->panelSummary(order: $order)['totalAmount'], $totals['total_amount'], 0.000001);
    }

    #[Test]
    public function the_tracking_percent_extra_discount_is_taken_after_item_and_coupon_discounts(): void
    {
        $order = $this->order(['extra_discount_type' => 'percent', 'extra_discount' => 10]);

        $totals = $this->trackingTotals(order: $order);

        $this->assertEqualsWithDelta(8.0, $totals['extra_discount'], 0.000001);
        $this->assertTrue($totals['shows_extra_discount']);
        $this->assertEqualsWithDelta(90.0, $totals['total_amount'], 0.000001);
        $this->assertEqualsWithDelta($this->panelSummary(order: $order)['totalAmount'], $totals['total_amount'], 0.000001);
    }

    #[Test]
    public function the_tracking_page_hides_a_free_delivery_extra_discount_and_an_absent_referral(): void
    {
        $totals = $this->trackingTotals(order: $this->order(['is_shipping_free' => 1, 'extra_discount' => 10]));

        $this->assertFalse($totals['shows_extra_discount']);
        $this->assertFalse($totals['shows_referral_discount']);
        $this->assertEqualsWithDelta(88.0, $totals['total_amount'], 0.000001);
    }

    #[Test]
    public function the_vendor_order_resource_multiplies_each_line_price_by_its_quantity(): void
    {
        $data = OrderResource::make($this->order())->resolve(Request::create('/'));

        $this->assertEqualsWithDelta(100.0, $data['total_product_price'], 0.000001);
        $this->assertEqualsWithDelta(10.0, $data['total_product_discount'], 0.000001);
    }

    #[Test]
    public function the_vendor_order_resource_reads_the_order_tax_column_even_with_lines_loaded(): void
    {
        $data = OrderResource::make($this->order(['total_tax_amount' => 7.5]))->resolve(Request::create('/'));

        $this->assertEqualsWithDelta(7.5, (float) $data['total_tax_amount'], 0.000001);
    }

    private function order(array $attributes = []): Order
    {
        $order = (new Order)->forceFill([
            'id' => 100001,
            'order_type' => 'default_type',
            'shipping_cost' => 10,
            'is_shipping_free' => 0,
            'extra_discount' => 0,
            'extra_discount_type' => 'amount',
            'discount_amount' => 10,
            'refer_and_earn_discount' => 0,
            'total_tax_amount' => 8,
            'tax_model' => 'exclude',
            'paid_amount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            ...$attributes,
        ]);

        $order->setRelation('orderDetails', new Collection([
            (new OrderDetail)->forceFill(['price' => 20, 'qty' => 3, 'discount' => 6, 'tax' => 1]),
            (new OrderDetail)->forceFill(['price' => 40, 'qty' => 1, 'discount' => 4, 'tax' => 1]),
        ]));

        return $order;
    }

    private function trackingTotals(Order $order): array
    {
        $method = new ReflectionMethod(TrackOrderController::class, 'getOrderTotals');

        return $method->invoke(app(TrackOrderController::class), $order);
    }

    private function panelSummary(Order $order): array
    {
        return OrderManager::getOrderTotalPriceSummary(order: (clone $order)->setRelation('details', $order->orderDetails));
    }
}
