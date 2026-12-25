<?php

namespace Tests\Feature\Promotion;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\DealType;
use App\Http\Controllers\Admin\Analytics\PromotionalDealsController;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Models\Admin;
use App\Services\New\OrderService;
use App\Services\New\Promotion\PromotionAttributionResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminDealVendorProductTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ORDER_DATE = '2031-03-14 12:00:00';

    private const DEAL_TYPES = [DealExposureType::FLASH, DealExposureType::FEATURED, DealExposureType::DEAL_OF_THE_DAY];

    private array $productsByType = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        session(['local' => 'en']);
        $this->seedAdminDealsWithInHouseAndVendorProducts();
    }

    public function test_an_admin_deal_tags_its_in_house_and_its_vendor_products_at_checkout(): void
    {
        $productIds = array_merge(...array_values(array_map('array_values', $this->productsByType)));
        $deals = app(PromotionAttributionResolver::class)->exposureFor(productIds: $productIds, businessModule: BusinessModule::RETAIL, at: Carbon::parse(self::ORDER_DATE))['deals'];

        foreach ($this->productsByType as $type => $products) {
            foreach ($products as $owner => $productId) {
                $this->assertSame($type, $deals[$productId]['type'] ?? null, "{$owner} product in {$type}");
            }
        }
    }

    public function test_the_deal_performance_panel_shows_in_house_and_vendor_products_of_every_admin_deal(): void
    {
        $this->placeOrdersForEveryDealProduct();
        $expected = [AnalyticsPeriod::SCOPE_ALL => '2 orders', AnalyticsPeriod::SCOPE_ADMIN => '1 order', AnalyticsPeriod::SCOPE_VENDOR => '1 order'];
        $labels = ['Flash sale', 'Featured deal', 'Deal of the day'];

        foreach ($expected as $scope => $orders) {
            $types = collect($this->dealsViewData(scope: $scope)['overall']['types'])->keyBy('label');

            foreach ($labels as $label) {
                $this->assertSame($orders, $types[$label]['orders'], "{$label} under {$scope}");
            }
        }
    }

    private function seedAdminDealsWithInHouseAndVendorProducts(): void
    {
        $taken = array_merge(DB::table('flash_deal_products')->pluck('product_id')->all(), DB::table('deal_of_the_days')->pluck('product_id')->all());
        $inHouse = $this->freeProducts(addedBy: 'admin', excluded: $taken);
        $vendor = $this->freeProducts(addedBy: 'seller', excluded: $taken);

        foreach (self::DEAL_TYPES as $index => $type) {
            $this->productsByType[$type] = ['in-house' => $inHouse[$index], 'vendor' => $vendor[$index]];
        }

        foreach ([DealExposureType::FLASH => DealType::FLASH, DealExposureType::FEATURED => DealType::FEATURED] as $type => $dealType) {
            $dealId = DB::table('flash_deals')->insertGetId([
                'title' => "Admin {$type} with vendor products", 'start_date' => '2031-03-01', 'end_date' => '2031-03-31', 'status' => 1, 'featured' => 0,
                'deal_type' => $dealType, 'slug' => "admin-{$type}-vendor-products-990601", 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
            ]);

            foreach ($this->productsByType[$type] as $productId) {
                DB::table('flash_deal_products')->insert(['flash_deal_id' => $dealId, 'product_id' => $productId, 'discount' => 0, 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE]);
            }
        }

        foreach ($this->productsByType[DealExposureType::DEAL_OF_THE_DAY] as $productId) {
            DB::table('deal_of_the_days')->insert(['title' => 'Admin deal of the day', 'product_id' => $productId, 'discount' => 0, 'discount_type' => 'amount', 'status' => 1, 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE]);
        }
    }

    private function freeProducts(string $addedBy, array $excluded): array
    {
        $ids = DB::table('products')->where('added_by', $addedBy)->whereNotIn('id', $excluded)->orderBy('id')->limit(count(self::DEAL_TYPES))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if (count($ids) < count(self::DEAL_TYPES)) {
            $this->markTestSkipped("Not enough {$addedBy} products outside a deal in the snapshot.");
        }

        return $ids;
    }

    private function placeOrdersForEveryDealProduct(): void
    {
        $resolver = app(PromotionAttributionResolver::class);

        foreach ($this->productsByType as $products) {
            foreach ($products as $owner => $productId) {
                $isInHouse = $owner === 'in-house';
                $orderId = DB::table('orders')->insertGetId([
                    'customer_id' => 990611, 'is_guest' => 0, 'seller_id' => $isInHouse ? 1 : (int) DB::table('products')->where('id', $productId)->value('user_id'),
                    'seller_is' => $isInHouse ? OrderService::SELLER_IS_ADMIN : OrderService::SELLER_IS_SELLER, 'business_module' => BusinessModule::RETAIL,
                    'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => 50,
                    'discount_amount' => 0, 'extra_discount' => 0, 'is_shipping_free' => 0, 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
                ]);
                $exposure = $resolver->exposureFor(productIds: [$productId], businessModule: BusinessModule::RETAIL, at: Carbon::parse(self::ORDER_DATE));

                DB::table('order_details')->insert([
                    'order_id' => $orderId, 'product_id' => $productId, 'seller_id' => 1, 'qty' => 1, 'price' => 50, 'tax' => 0, 'discount' => 0,
                    'delivery_status' => 'delivered', 'payment_status' => 'paid', 'created_at' => self::ORDER_DATE, 'updated_at' => self::ORDER_DATE,
                ] + $resolver->attributionFor(productId: $productId, product: [], unitPrice: 50, exposure: $exposure, discountPerUnit: 0));
            }
        }
    }

    private function dealsViewData(string $scope): array
    {
        $this->actingAs($this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin'), 'admin');
        $this->app->instance('request', Request::create('/admin/analytics/deals', 'GET', ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-03-14', 'to' => '2031-03-14', 'scope' => $scope]));

        return app(PromotionalDealsController::class)->index(app(MarketingFilterRequest::class))->getData();
    }
}
