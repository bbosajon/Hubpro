<?php

namespace Tests\Feature\Promotion;

use App\Models\OrderDetail;
use App\Services\New\OrderDetailService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PricePromotionBaselineTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990101;

    private const PRODUCT_ID = 990102;

    private const SELLER_ID = 990103;

    private const UNIT_PRICE = 200.0;

    private const QUANTITY = 3;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public static function discountedAmountCases(): array
    {
        return [
            'no discount' => [self::product(), 0.0],
            'product percent discount' => [self::product(discountType: 'percent', discount: 20), 40.0],
            'product flat discount' => [self::product(discountType: 'flat', discount: 15), 15.0],
            'clearance percentage' => [self::product(clearance: ['discount_type' => 'percentage', 'discount_amount' => 30]), 60.0],
            'clearance flat' => [self::product(clearance: ['discount_type' => 'flat', 'discount_amount' => 5]), 5.0],
            'clearance beats the product discount' => [self::product(discountType: 'percent', discount: 20, clearance: ['discount_type' => 'percentage', 'discount_amount' => 30]), 60.0],
            'flash deal membership leaves the price alone' => [self::product(flashDeal: ['flash_deal_id' => 1, 'discount' => 20, 'discount_type' => 'percent']), 0.0],
            'flash deal membership keeps the product discount' => [self::product(discountType: 'flat', discount: 15, flashDeal: ['flash_deal_id' => 1, 'discount' => 20, 'discount_type' => 'percent']), 15.0],
            'deal of the day leaves the price alone' => [self::product(dealOfTheDay: ['discount' => 30, 'discount_type' => 'percent']), 0.0],
            'clearance beats flash deal and deal of the day' => [self::product(clearance: ['discount_type' => 'flat', 'discount_amount' => 5], flashDeal: ['flash_deal_id' => 1, 'discount' => 20, 'discount_type' => 'percent'], dealOfTheDay: ['discount' => 30, 'discount_type' => 'percent']), 5.0],
        ];
    }

    #[DataProvider('discountedAmountCases')]
    public function test_the_applied_discount_comes_only_from_the_clearance_sale_or_the_product(array $product, float $expectedPerUnit): void
    {
        $this->assertEqualsWithDelta($expectedPerUnit, getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: self::UNIT_PRICE), 0.0001);
    }

    public function test_the_applied_discount_type_is_the_clearance_type_when_a_clearance_sale_is_active(): void
    {
        $withClearance = self::product(discountType: 'percent', discount: 20, clearance: ['discount_type' => 'flat', 'discount_amount' => 5]);

        $this->assertSame('flat', getProductPriceByType(product: $withClearance, type: 'discount_type'));
        $this->assertSame('percent', getProductPriceByType(product: self::product(discountType: 'percent', discount: 20), type: 'discount_type'));
    }

    #[DataProvider('discountedAmountCases')]
    public function test_a_placed_checkout_line_stores_the_applied_discount_and_returns_the_final_amount(array $product, float $expectedPerUnit): void
    {
        $result = app(OrderDetailService::class)->createPlacedOrderDetail(
            orderId: self::ORDER_ID,
            cartItem: $this->checkoutCartItem(),
            productSnapshot: $product,
            appliedTaxAmount: 0,
        );

        $line = OrderDetail::query()->findOrFail($result['id']);

        $this->assertSame(self::ORDER_ID, $line->order_id);
        $this->assertSame(self::PRODUCT_ID, $line->product_id);
        $this->assertSame(self::QUANTITY, $line->qty);
        $this->assertEqualsWithDelta(self::UNIT_PRICE, $line->price, 0.0001);
        $this->assertEqualsWithDelta($expectedPerUnit * self::QUANTITY, $line->discount, 0.0001);
        $this->assertSame(OrderDetailService::DISCOUNT_TYPE_ON_PRODUCT, $line->discount_type);
        $this->assertEqualsWithDelta((self::UNIT_PRICE - $expectedPerUnit) * self::QUANTITY, $result['final_amount'], 0.0001);
    }

    public function test_a_pos_line_stores_the_discount_it_is_given_and_is_marked_delivered_and_paid(): void
    {
        $perUnit = 12.5;

        $this->assertTrue(app(OrderDetailService::class)->createPosOrderLine(
            orderId: self::ORDER_ID,
            cartItem: ['id' => self::PRODUCT_ID, 'quantity' => self::QUANTITY, 'price' => self::UNIT_PRICE, 'applied_tax_amount' => 0, 'discount' => $perUnit, 'variation' => []],
            productSnapshot: self::product(),
            variant: null,
            sellerId: self::SELLER_ID,
        ));

        $line = OrderDetail::query()->where('order_id', self::ORDER_ID)->sole();

        $this->assertSame(self::PRODUCT_ID, $line->product_id);
        $this->assertEqualsWithDelta($perUnit * self::QUANTITY, $line->discount, 0.0001);
        $this->assertSame(OrderDetailService::DISCOUNT_TYPE_ON_PRODUCT, $line->discount_type);
        $this->assertSame(OrderDetailService::DELIVERY_STATUS_DELIVERED, $line->delivery_status);
        $this->assertSame(OrderDetailService::PAYMENT_STATUS_PAID, $line->payment_status);
    }

    public function test_an_edited_line_is_updated_in_place_and_keeps_the_discount_type_it_is_given(): void
    {
        $service = app(OrderDetailService::class);
        $editedAt = Carbon::parse('2031-03-10 12:00:00');

        $first = $service->upsertEditedLine(orderId: self::ORDER_ID, item: $this->editedItem(qty: 2, discount: 10, discountType: 'percent'), appliedTaxAmount: 0, editedAt: $editedAt);
        $second = $service->upsertEditedLine(orderId: self::ORDER_ID, item: $this->editedItem(qty: 5, discount: 4, discountType: 'flat'), appliedTaxAmount: 0, editedAt: $editedAt);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, OrderDetail::query()->where('order_id', self::ORDER_ID)->count());

        $line = OrderDetail::query()->findOrFail($second->id);

        $this->assertSame(5, $line->qty);
        $this->assertEqualsWithDelta(20.0, $line->discount, 0.0001);
        $this->assertSame('flat', $line->discount_type);
    }

    private static function product(?string $discountType = null, float $discount = 0, ?array $clearance = null, ?array $flashDeal = null, ?array $dealOfTheDay = null): array
    {
        return [
            'id' => self::PRODUCT_ID,
            'unit_price' => self::UNIT_PRICE,
            'discount' => $discount,
            'discount_type' => $discountType,
            'clearanceSale' => $clearance,
            'flashDealProducts' => $flashDeal === null ? [] : [$flashDeal],
            'dealOfTheDay' => $dealOfTheDay,
        ];
    }

    private function checkoutCartItem(): array
    {
        return [
            'product_id' => self::PRODUCT_ID,
            'seller_id' => self::SELLER_ID,
            'quantity' => self::QUANTITY,
            'price' => self::UNIT_PRICE,
            'variant' => null,
            'variations' => null,
        ];
    }

    private function editedItem(int $qty, float $discount, string $discountType): array
    {
        return [
            'product_id' => self::PRODUCT_ID,
            'seller_id' => self::SELLER_ID,
            'variant' => null,
            'qty' => $qty,
            'price' => self::UNIT_PRICE,
            'discount' => $discount,
            'discount_type' => $discountType,
        ];
    }
}
