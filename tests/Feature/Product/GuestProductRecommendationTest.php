<?php

namespace Tests\Feature\Product;

use App\Models\Product;
use App\Models\ProductView;
use App\Models\User;
use App\Services\New\ProductViewService;
use App\Services\ProductRecommendationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Services\BusinessSettingService;
use Modules\Wholesale\app\Services\ProductRecommendationService as WholesaleProductRecommendationService;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class GuestProductRecommendationTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    private const VIEWER_ID = 987001;

    private const FIRST_PRODUCT_ID = 987101;

    private const VIEWED_PRODUCT_ID = 987102;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        $this->pinBusinessSetting(type: 'product_recommendation_setup', value: ['status' => 1]);
    }

    public function test_a_guest_view_moves_the_product_up_the_home_list(): void
    {
        session(['guest_id' => self::VIEWER_ID]);

        (new ProductRecommendationService)->recordView(productId: self::VIEWED_PRODUCT_ID);

        $this->assertDatabaseHas('product_views', [
            'customer_id' => self::VIEWER_ID,
            'is_guest' => 1,
            'product_id' => self::VIEWED_PRODUCT_ID,
        ]);
        $this->assertSame([self::VIEWED_PRODUCT_ID, self::FIRST_PRODUCT_ID], $this->reorderedIds(service: new ProductRecommendationService));
    }

    public function test_a_guest_search_is_recorded_for_the_guest(): void
    {
        session(['guest_id' => self::VIEWER_ID]);

        (new ProductRecommendationService)->recordSearch(keyword: '  Wireless   Speaker ');

        $this->assertDatabaseHas('customer_searches', [
            'customer_id' => self::VIEWER_ID,
            'is_guest' => 1,
            'keyword' => 'wireless speaker',
        ]);
    }

    public function test_a_guest_and_a_customer_with_the_same_id_keep_separate_histories(): void
    {
        $customer = $this->createCustomer();
        ProductView::query()->create([
            'customer_id' => $customer->id,
            'is_guest' => false,
            'product_id' => self::FIRST_PRODUCT_ID,
            'view_count' => 5,
            'viewed_at' => now(),
        ]);
        session(['guest_id' => $customer->id]);

        (new ProductRecommendationService)->recordView(productId: self::VIEWED_PRODUCT_ID);

        $this->assertSame([self::VIEWED_PRODUCT_ID, self::FIRST_PRODUCT_ID], $this->reorderedIds(service: new ProductRecommendationService));

        $this->actingAs($customer, 'customer');

        $this->assertSame([self::FIRST_PRODUCT_ID, self::VIEWED_PRODUCT_ID], $this->reorderedIds(service: new ProductRecommendationService));
        $this->assertSame([self::FIRST_PRODUCT_ID], app(ProductViewService::class)->getRecentlyViewedProductIds(customerId: $customer->id, excludeProductId: null, dataLimit: 10));
    }

    public function test_a_customer_view_still_personalises_after_the_change(): void
    {
        $customer = $this->createCustomer();
        $this->actingAs($customer, 'customer');

        (new ProductRecommendationService)->recordView(productId: self::VIEWED_PRODUCT_ID);

        $this->assertDatabaseHas('product_views', ['customer_id' => $customer->id, 'is_guest' => 0, 'product_id' => self::VIEWED_PRODUCT_ID]);
        $this->assertSame([self::VIEWED_PRODUCT_ID, self::FIRST_PRODUCT_ID], $this->reorderedIds(service: new ProductRecommendationService));
    }

    public function test_nothing_changes_when_the_admin_switch_is_off(): void
    {
        $this->pinBusinessSetting(type: 'product_recommendation_setup', value: ['status' => 0]);
        session(['guest_id' => self::VIEWER_ID]);

        (new ProductRecommendationService)->recordView(productId: self::VIEWED_PRODUCT_ID);

        $this->assertDatabaseMissing('product_views', ['customer_id' => self::VIEWER_ID, 'is_guest' => 1]);
        $this->assertSame([self::FIRST_PRODUCT_ID, self::VIEWED_PRODUCT_ID], $this->reorderedIds(service: new ProductRecommendationService));
    }

    public function test_a_visitor_without_a_guest_id_gets_the_original_order(): void
    {
        $this->assertFalse((new ProductRecommendationService)->isActive());
        $this->assertSame([self::FIRST_PRODUCT_ID, self::VIEWED_PRODUCT_ID], $this->reorderedIds(service: new ProductRecommendationService));
    }

    public function test_wholesale_personalises_for_a_guest_when_its_switch_is_on(): void
    {
        $this->pinBusinessSetting(type: BusinessSettingService::PRODUCT_RECOMMENDATION_STATUS_KEY, value: 1);
        session(['guest_id' => self::VIEWER_ID]);

        (new WholesaleProductRecommendationService)->recordView(productId: self::VIEWED_PRODUCT_ID);

        $this->assertTrue((new WholesaleProductRecommendationService)->isActive());
        $this->assertSame([self::VIEWED_PRODUCT_ID, self::FIRST_PRODUCT_ID], $this->reorderedIds(service: new WholesaleProductRecommendationService));
    }

    private function createCustomer(): User
    {
        return User::query()->create([
            'name' => 'Guest',
            'f_name' => 'Guest',
            'l_name' => 'Recommendation',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::random(10).'@guest-recommendation.test',
            'password' => bcrypt('password'),
            'is_active' => 1,
        ]);
    }

    private function reorderedIds(ProductRecommendationService $service): array
    {
        $products = new Collection([
            (new Product)->forceFill(['id' => self::FIRST_PRODUCT_ID]),
            (new Product)->forceFill(['id' => self::VIEWED_PRODUCT_ID]),
        ]);

        return $service->reorder($products)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }
}
