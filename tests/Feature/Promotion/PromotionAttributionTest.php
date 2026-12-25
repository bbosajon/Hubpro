<?php

namespace Tests\Feature\Promotion;

use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\PromotionType;
use App\Models\OrderDetail;
use App\Services\New\OrderDetailService;
use App\Services\New\Promotion\PromotionAttributionResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PromotionAttributionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_ID = 990201;

    private const PRODUCT_ID = 990202;

    private const OTHER_PRODUCT_ID = 990203;

    private const SELLER_ID = 990204;

    private const UNIT_PRICE = 200.0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_line_with_no_discount_has_no_price_promotion(): void
    {
        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $this->product(), unitPrice: self::UNIT_PRICE, exposure: $this->noExposure());

        $this->assertNull($attribution['promotion_type']);
        $this->assertNull($attribution['promotion_id']);
        $this->assertNull($attribution['deal_type']);
    }

    public function test_a_product_discount_is_its_own_promotion_bucket(): void
    {
        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $this->product(discountType: 'percent', discount: 20), unitPrice: self::UNIT_PRICE, exposure: $this->noExposure());

        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $attribution['promotion_type']);
        $this->assertNull($attribution['promotion_id']);
        $this->assertSame('percent', $attribution['promotion_discount_type']);
    }

    public function test_an_active_clearance_sale_beats_the_product_discount_and_names_its_setup(): void
    {
        $product = $this->product(discountType: 'percent', discount: 20, clearance: ['setup_id' => 77, 'discount_type' => 'flat', 'discount_amount' => 5]);

        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $product, unitPrice: self::UNIT_PRICE, exposure: $this->noExposure());

        $this->assertSame(PromotionType::CLEARANCE, $attribution['promotion_type']);
        $this->assertSame(77, $attribution['promotion_id']);
        $this->assertSame('flat', $attribution['promotion_discount_type']);
    }

    public function test_a_running_campaign_beats_clearance_and_fills_the_campaign_id(): void
    {
        $product = $this->product(discountType: 'percent', discount: 20, clearance: ['setup_id' => 77, 'discount_type' => 'flat', 'discount_amount' => 5]);
        $exposure = ['deals' => [], 'campaigns' => [self::PRODUCT_ID => ['id' => 9, 'title' => 'Winter push']]];

        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $product, unitPrice: self::UNIT_PRICE, exposure: $exposure);

        $this->assertSame(PromotionType::CAMPAIGN, $attribution['promotion_type']);
        $this->assertSame(9, $attribution['promotion_id']);
        $this->assertSame('Winter push', $attribution['promotion_title']);
        $this->assertSame(9, $attribution['campaign_id']);
    }

    public function test_a_campaign_without_a_discount_on_the_line_is_not_a_price_promotion(): void
    {
        $exposure = ['deals' => [], 'campaigns' => [self::PRODUCT_ID => ['id' => 9, 'title' => 'Winter push']]];

        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $this->product(), unitPrice: self::UNIT_PRICE, exposure: $exposure);

        $this->assertNull($attribution['promotion_type']);
        $this->assertNull($attribution['campaign_id']);
    }

    public function test_deal_exposure_is_tagged_beside_the_price_promotion_and_never_changes_the_price(): void
    {
        $product = $this->product(discountType: 'flat', discount: 15);
        $exposure = ['deals' => [self::PRODUCT_ID => ['type' => DealExposureType::FLASH, 'id' => 4, 'title' => 'Midnight sale']], 'campaigns' => []];
        $priceBefore = getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: self::UNIT_PRICE);

        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $product, unitPrice: self::UNIT_PRICE, exposure: $exposure);

        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $attribution['promotion_type']);
        $this->assertSame(DealExposureType::FLASH, $attribution['deal_type']);
        $this->assertSame(4, $attribution['deal_id']);
        $this->assertSame('Midnight sale', $attribution['deal_title']);
        $this->assertSame($priceBefore, getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: self::UNIT_PRICE));
    }

    public function test_a_deal_product_without_a_discount_keeps_the_deal_tag_only(): void
    {
        $exposure = ['deals' => [self::PRODUCT_ID => ['type' => DealExposureType::DEAL_OF_THE_DAY, 'id' => 6, 'title' => 'Today']], 'campaigns' => []];

        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $this->product(), unitPrice: self::UNIT_PRICE, exposure: $exposure);

        $this->assertNull($attribution['promotion_type']);
        $this->assertSame(DealExposureType::DEAL_OF_THE_DAY, $attribution['deal_type']);
    }

    public function test_an_explicit_discount_per_unit_overrides_the_computed_one(): void
    {
        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: [], unitPrice: self::UNIT_PRICE, exposure: $this->noExposure(), discountPerUnit: 12.5);

        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $attribution['promotion_type']);
        $this->assertNull($attribution['promotion_discount_type']);
    }

    public function test_the_deal_of_the_day_wins_then_the_flash_deal_then_the_featured_deal(): void
    {
        $this->runningFlashDeal(id: 990301, dealType: 'flash_deal', productId: self::PRODUCT_ID, title: 'Flash');
        $this->runningFlashDeal(id: 990302, dealType: 'feature_deal', productId: self::PRODUCT_ID, title: 'Featured');
        $this->runningFlashDeal(id: 990303, dealType: 'feature_deal', productId: self::OTHER_PRODUCT_ID, title: 'Featured other');
        DB::table('deal_of_the_days')->insert(['id' => 990304, 'title' => 'Today', 'product_id' => self::OTHER_PRODUCT_ID, 'discount' => 30, 'discount_type' => 'percent', 'status' => 1]);

        $deals = $this->resolver()->exposureFor(productIds: [self::PRODUCT_ID, self::OTHER_PRODUCT_ID], businessModule: BusinessModule::RETAIL)['deals'];

        $this->assertSame(['type' => DealExposureType::FLASH, 'id' => 990301, 'title' => 'Flash'], $deals[self::PRODUCT_ID]);
        $this->assertSame(DealExposureType::DEAL_OF_THE_DAY, $deals[self::OTHER_PRODUCT_ID]['type']);
        $this->assertSame(990304, $deals[self::OTHER_PRODUCT_ID]['id']);
    }

    public function test_a_deal_of_the_day_is_exposed_when_it_is_the_only_deal(): void
    {
        DB::table('deal_of_the_days')->insert(['id' => 990304, 'title' => 'Today', 'product_id' => self::PRODUCT_ID, 'discount' => 30, 'discount_type' => 'percent', 'status' => 1]);

        $deals = $this->resolver()->exposureFor(productIds: [self::PRODUCT_ID], businessModule: BusinessModule::RETAIL)['deals'];

        $this->assertSame(DealExposureType::DEAL_OF_THE_DAY, $deals[self::PRODUCT_ID]['type']);
        $this->assertSame(990304, $deals[self::PRODUCT_ID]['id']);
    }

    public function test_switched_off_and_expired_deals_are_not_exposed(): void
    {
        $this->runningFlashDeal(id: 990311, dealType: 'flash_deal', productId: self::PRODUCT_ID, title: 'Off', status: 0);
        $this->runningFlashDeal(id: 990312, dealType: 'flash_deal', productId: self::OTHER_PRODUCT_ID, title: 'Ended', startOffset: -10, endOffset: -3);
        DB::table('deal_of_the_days')->insert(['id' => 990313, 'title' => 'Off today', 'product_id' => self::PRODUCT_ID, 'discount' => 30, 'discount_type' => 'percent', 'status' => 0]);

        $exposure = $this->resolver()->exposureFor(productIds: [self::PRODUCT_ID, self::OTHER_PRODUCT_ID], businessModule: BusinessModule::RETAIL);

        $this->assertSame([], $exposure['deals']);
    }

    public function test_wholesale_lines_never_receive_a_retail_deal_tag(): void
    {
        $this->runningFlashDeal(id: 990321, dealType: 'flash_deal', productId: self::PRODUCT_ID, title: 'Flash');

        $exposure = $this->resolver()->exposureFor(productIds: [self::PRODUCT_ID], businessModule: BusinessModule::WHOLESALE);

        $this->assertSame([], $exposure['deals']);
    }

    public function test_a_running_approved_campaign_is_exposed_for_wholesale_lines_only(): void
    {
        $productId = $this->existingProductId();
        $this->approvedCampaign(campaignId: 990331, productId: $productId, startOffset: -2, endOffset: 5);

        $wholesale = $this->resolver()->exposureFor(productIds: [$productId], businessModule: BusinessModule::WHOLESALE);
        $retail = $this->resolver()->exposureFor(productIds: [$productId], businessModule: BusinessModule::RETAIL);

        $this->assertSame(990331, $wholesale['campaigns'][$productId]['id']);
        $this->assertSame([], $retail['campaigns']);
    }

    public function test_an_ended_campaign_is_not_exposed(): void
    {
        $productId = $this->existingProductId();
        $this->approvedCampaign(campaignId: 990332, productId: $productId, startOffset: -10, endOffset: -3);

        $this->assertSame([], $this->resolver()->exposureFor(productIds: [$productId], businessModule: BusinessModule::WHOLESALE)['campaigns']);
    }

    public function test_a_placed_line_stores_the_attribution_and_the_same_price_as_before(): void
    {
        $product = $this->product(discountType: 'percent', discount: 20);
        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: $product, unitPrice: self::UNIT_PRICE, exposure: ['deals' => [self::PRODUCT_ID => ['type' => DealExposureType::FEATURED, 'id' => 3, 'title' => 'Featured']], 'campaigns' => []]);

        $result = app(OrderDetailService::class)->createPlacedOrderDetail(
            orderId: self::ORDER_ID,
            cartItem: ['product_id' => self::PRODUCT_ID, 'seller_id' => self::SELLER_ID, 'quantity' => 3, 'price' => self::UNIT_PRICE, 'variant' => null, 'variations' => null],
            productSnapshot: $product,
            appliedTaxAmount: 0,
            attribution: $attribution,
        );

        $line = OrderDetail::query()->findOrFail($result['id']);

        $this->assertEqualsWithDelta(120.0, $line->discount, 0.0001);
        $this->assertEqualsWithDelta(480.0, $result['final_amount'], 0.0001);
        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $line->promotion_type);
        $this->assertSame('percent', $line->promotion_discount_type);
        $this->assertSame(DealExposureType::FEATURED, $line->deal_type);
        $this->assertSame(3, $line->deal_id);
        $this->assertSame('Featured', $line->deal_title);
    }

    public function test_a_line_placed_without_attribution_keeps_the_columns_empty(): void
    {
        $result = app(OrderDetailService::class)->createPlacedOrderDetail(
            orderId: self::ORDER_ID,
            cartItem: ['product_id' => self::PRODUCT_ID, 'seller_id' => self::SELLER_ID, 'quantity' => 1, 'price' => self::UNIT_PRICE, 'variant' => null, 'variations' => null],
            productSnapshot: $this->product(),
            appliedTaxAmount: 0,
        );

        $line = OrderDetail::query()->findOrFail($result['id']);

        $this->assertNull($line->promotion_type);
        $this->assertNull($line->deal_type);
        $this->assertNull($line->campaign_id);
    }

    public function test_a_pos_line_stores_the_attribution(): void
    {
        $attribution = $this->resolver()->attributionFor(productId: self::PRODUCT_ID, product: [], unitPrice: self::UNIT_PRICE, exposure: $this->noExposure(), discountPerUnit: 10);

        app(OrderDetailService::class)->createPosOrderLine(
            orderId: self::ORDER_ID,
            cartItem: ['id' => self::PRODUCT_ID, 'quantity' => 2, 'price' => self::UNIT_PRICE, 'applied_tax_amount' => 0, 'discount' => 10, 'variation' => []],
            productSnapshot: [],
            variant: null,
            sellerId: self::SELLER_ID,
            attribution: $attribution,
        );

        $line = OrderDetail::query()->where('order_id', self::ORDER_ID)->sole();

        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $line->promotion_type);
        $this->assertEqualsWithDelta(20.0, $line->discount, 0.0001);
    }

    public function test_the_generic_create_path_stores_the_attribution_columns(): void
    {
        $line = app(OrderDetailService::class)->create(data: [
            'order_id' => self::ORDER_ID,
            'product_id' => self::PRODUCT_ID,
            'seller_id' => self::SELLER_ID,
            'qty' => 1,
            'price' => self::UNIT_PRICE,
            'campaign_id' => 9,
            'promotion_type' => PromotionType::CAMPAIGN,
            'promotion_id' => 9,
            'deal_type' => DealExposureType::FLASH,
            'deal_id' => 4,
        ]);

        $fresh = OrderDetail::query()->findOrFail($line->id);

        $this->assertSame(9, $fresh->campaign_id);
        $this->assertSame(PromotionType::CAMPAIGN, $fresh->promotion_type);
        $this->assertSame(4, $fresh->deal_id);
    }

    public function test_an_edited_line_follows_the_currently_applied_promotion(): void
    {
        $service = app(OrderDetailService::class);
        $editedAt = Carbon::parse('2031-03-10 12:00:00');
        $item = ['product_id' => self::PRODUCT_ID, 'seller_id' => self::SELLER_ID, 'variant' => null, 'qty' => 2, 'price' => self::UNIT_PRICE, 'discount' => 10, 'discount_type' => 'percent'];

        $service->upsertEditedLine(orderId: self::ORDER_ID, item: $item, appliedTaxAmount: 0, editedAt: $editedAt, attribution: ['promotion_type' => PromotionType::CLEARANCE, 'promotion_id' => 5, 'deal_type' => null]);
        $service->upsertEditedLine(orderId: self::ORDER_ID, item: $item, appliedTaxAmount: 0, editedAt: $editedAt, attribution: ['promotion_type' => PromotionType::PRODUCT_DISCOUNT, 'promotion_id' => null, 'deal_type' => DealExposureType::FLASH, 'deal_id' => 4]);

        $line = OrderDetail::query()->where('order_id', self::ORDER_ID)->sole();

        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $line->promotion_type);
        $this->assertNull($line->promotion_id);
        $this->assertSame(DealExposureType::FLASH, $line->deal_type);
    }

    private function existingProductId(): int
    {
        return (int) DB::table('products')->orderBy('id')->value('id');
    }

    private function resolver(): PromotionAttributionResolver
    {
        return app(PromotionAttributionResolver::class);
    }

    private function noExposure(): array
    {
        return ['deals' => [], 'campaigns' => []];
    }

    private function product(?string $discountType = null, float $discount = 0, ?array $clearance = null): array
    {
        return [
            'id' => self::PRODUCT_ID,
            'unit_price' => self::UNIT_PRICE,
            'discount' => $discount,
            'discount_type' => $discountType,
            'clearanceSale' => $clearance,
        ];
    }

    private function runningFlashDeal(int $id, string $dealType, int $productId, string $title, int $status = 1, int $startOffset = -2, int $endOffset = 5): void
    {
        DB::table('flash_deals')->insert([
            'id' => $id,
            'title' => $title,
            'deal_type' => $dealType,
            'status' => $status,
            'start_date' => Carbon::now()->addDays($startOffset)->toDateString(),
            'end_date' => Carbon::now()->addDays($endOffset)->toDateString(),
        ]);
        DB::table('flash_deal_products')->insert(['flash_deal_id' => $id, 'product_id' => $productId, 'discount' => 0, 'discount_type' => 'percent']);
    }

    private function approvedCampaign(int $campaignId, int $productId, int $startOffset, int $endOffset): void
    {
        DB::table('campaigns')->insert([
            'id' => $campaignId,
            'business_module' => BusinessModule::WHOLESALE,
            'title' => 'Campaign '.$campaignId,
            'start_date' => Carbon::now()->addDays($startOffset),
            'end_date' => Carbon::now()->addDays($endOffset),
            'status' => 1,
        ]);
        $shopId = DB::table('campaign_shops')->insertGetId(['campaign_id' => $campaignId, 'seller_id' => self::SELLER_ID, 'status' => 'approved', 'is_active' => 1]);
        DB::table('campaign_shop_products')->insert(['campaign_shop_id' => $shopId, 'product_id' => $productId, 'discount' => 10]);
    }
}
