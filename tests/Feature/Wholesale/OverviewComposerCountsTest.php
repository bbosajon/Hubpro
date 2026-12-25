<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Review;
use App\Observers\Cache\CacheGroupObserver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Modules\Wholesale\app\Services\OrderService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\ReviewService;
use Modules\Wholesale\app\View\Composers\Admin\InhouseShopOverviewComposer;
use Modules\Wholesale\app\View\Composers\Admin\VendorOverviewComposer;
use Modules\Wholesale\app\View\Composers\Vendor\ShopOverviewComposer;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class OverviewComposerCountsTest extends TestCase
{
    use DatabaseTransactions;
    use RequiresWholesaleAddon;

    private const SELLER_ID = 987001;

    private const OTHER_SELLER_ID = 987002;

    private ProductWholesaleService $productService;

    private OrderService $orderService;

    private ReviewService $reviewService;

    private int $baselineInHouseProducts = 0;

    private int $baselineInHouseOrders = 0;

    private int $baselineInHouseReviews = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->productService = app(ProductWholesaleService::class);
        $this->orderService = app(OrderService::class);
        $this->reviewService = app(ReviewService::class);

        $this->baselineInHouseProducts = $this->productService->getInHouseProductCount();
        $this->baselineInHouseOrders = $this->orderService->getInHouseCount();
        $this->baselineInHouseReviews = $this->reviewService->getProductOwnerRatingSummary(addedBy: ProductWholesaleService::ADDED_BY_ADMIN, precision: 1)['total_review'];

        $this->seedCatalogue();
        CacheGroupObserver::forgetGroupsOf(model: Review::class);
    }

    public function test_seller_counts_equal_the_hydrated_list_counts(): void
    {
        $legacyProducts = $this->productService->getList(
            dataLimit: 'all',
            filters: ['seller_id' => self::SELLER_ID, 'added_by' => ProductWholesaleService::ADDED_BY_SELLER],
        )->count();
        $legacyOrders = $this->orderService->getList(
            dataLimit: 'all',
            filters: ['seller_id' => self::SELLER_ID, 'seller_is' => OrderService::SELLER_IS_SELLER],
        )->count();

        $this->assertSame(3, $legacyProducts);
        $this->assertSame($legacyProducts, $this->productService->getSellerProductCount(sellerId: self::SELLER_ID));
        $this->assertSame(2, $legacyOrders);
        $this->assertSame($legacyOrders, $this->orderService->count(
            filters: ['seller_id' => self::SELLER_ID, 'seller_is' => OrderService::SELLER_IS_SELLER],
        ));
    }

    public function test_in_house_counts_equal_the_id_list_counts(): void
    {
        $this->assertSame($this->productService->getInHouseIdQuery()->count(), $this->productService->getInHouseProductCount());
        $this->assertSame($this->baselineInHouseProducts + 2, $this->productService->getInHouseProductCount());
        $this->assertSame($this->baselineInHouseOrders + 1, $this->orderService->getInHouseCount());
    }

    public function test_seller_rating_summary_equals_the_id_list_summary(): void
    {
        $ids = $this->productService->getList(
            dataLimit: 'all',
            filters: ['seller_id' => self::SELLER_ID, 'added_by' => ProductWholesaleService::ADDED_BY_SELLER],
        )->pluck('id')->all();

        foreach ([false, true] as $includeInactive) {
            $legacy = $this->reviewService->getRatingSummary(
                filters: ['product_id' => $ids],
                precision: 1,
                includeInactive: $includeInactive,
            );
            $current = $this->reviewService->getProductOwnerRatingSummary(
                addedBy: ProductWholesaleService::ADDED_BY_SELLER,
                sellerId: self::SELLER_ID,
                precision: 1,
                includeInactive: $includeInactive,
            );

            $this->assertEquals($legacy, $current);
        }

        $this->assertSame(2, $this->reviewService->getProductOwnerRatingSummary(
            addedBy: ProductWholesaleService::ADDED_BY_SELLER,
            sellerId: self::SELLER_ID,
        )['total_review']);
    }

    public function test_in_house_rating_summary_equals_the_id_list_summary(): void
    {
        $legacy = $this->reviewService->getRatingSummary(
            filters: ['product_id' => $this->productService->getInHouseIdQuery()],
            precision: 1,
        );
        $current = $this->reviewService->getProductOwnerRatingSummary(
            addedBy: ProductWholesaleService::ADDED_BY_ADMIN,
            precision: 1,
        );

        $this->assertEquals($legacy, $current);
        $this->assertSame($this->baselineInHouseReviews + 1, $current['total_review']);
    }

    public function test_composers_publish_the_legacy_numbers_without_loading_rows(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $seller = (object) ['id' => self::SELLER_ID];
        $vendorView = $this->composeVendorOverview($seller);
        $shopView = $this->composeShopOverview();
        $inHouseView = $this->composeInHouseOverview();

        $this->assertSame([3, 2], array_values($vendorView->getData()['statMetrics']));
        $this->assertSame([3, 2], array_values($shopView->getData()['statMetrics']));
        $this->assertSame([$this->baselineInHouseProducts + 2, $this->baselineInHouseOrders + 1], array_values($inHouseView->getData()['statMetrics']));
        $this->assertSame(2, $vendorView->getData()['statRating']['ratings']);
        $this->assertSame($this->baselineInHouseReviews + 1, $inHouseView->getData()['statRating']['ratings']);

        foreach ($queries as $sql) {
            if (preg_match('/from `(products|orders)`/i', $sql) === 1) {
                $this->assertStringContainsString('count(*)', strtolower($sql), $sql);
            }
        }
    }

    private function composeVendorOverview(object $seller): View
    {
        $model = new class extends Model
        {
            protected $guarded = [];
        };
        $model->forceFill(['id' => $seller->id]);
        $view = $this->viewWith(['seller' => $model]);
        app(VendorOverviewComposer::class)->compose($view);

        return $view;
    }

    private function composeShopOverview(): View
    {
        $shop = new class extends Model
        {
            protected $guarded = [];
        };
        $shop->forceFill(['seller_id' => self::SELLER_ID, 'wholesale_temporary_close' => 0]);
        $view = $this->viewWith(['shop' => $shop]);
        app(ShopOverviewComposer::class)->compose($view);

        return $view;
    }

    private function composeInHouseOverview(): View
    {
        $view = $this->viewWith([]);
        app(InhouseShopOverviewComposer::class)->compose($view);

        return $view;
    }

    private function viewWith(array $data): View
    {
        return view()->make('errors.404', $data);
    }

    private function seedCatalogue(): void
    {
        $sellerProducts = [
            $this->insertProduct('seller', self::SELLER_ID),
            $this->insertProduct('seller', self::SELLER_ID),
            $this->insertProduct('seller', self::SELLER_ID),
        ];
        $otherProduct = $this->insertProduct('seller', self::OTHER_SELLER_ID);
        $inHouseProducts = [$this->insertProduct('admin', 0), $this->insertProduct('admin', 0)];
        $retailProduct = $this->insertProduct('seller', self::SELLER_ID, BusinessModule::RETAIL);

        $this->insertReview($sellerProducts[0], 5, 'Great', 1);
        $this->insertReview($sellerProducts[1], 4, '', 1);
        $this->insertReview($sellerProducts[2], 3, 'Hidden', 0);
        $this->insertReview($otherProduct, 1, 'Other', 1);
        $this->insertReview($inHouseProducts[0], 2, 'Own', 1);
        $this->insertReview($retailProduct, 5, 'Retail', 1);

        $this->insertOrder('seller', self::SELLER_ID);
        $this->insertOrder('seller', self::SELLER_ID);
        $this->insertOrder('seller', self::OTHER_SELLER_ID);
        $this->insertOrder('admin', 0);
        $this->insertOrder('seller', self::SELLER_ID, BusinessModule::RETAIL);
    }

    private function insertProduct(string $addedBy, int $userId, string $module = BusinessModule::WHOLESALE): int
    {
        return (int) DB::table('products')->insertGetId([
            'added_by' => $addedBy,
            'user_id' => $userId,
            'name' => 'Overview fixture',
            'slug' => 'overview-fixture-'.uniqid(),
            'business_module' => $module,
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertReview(int $productId, int $rating, string $comment, int $status): void
    {
        DB::table('reviews')->insert([
            'product_id' => $productId,
            'customer_id' => 0,
            'rating' => $rating,
            'comment' => $comment,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertOrder(string $sellerIs, int $sellerId, string $module = BusinessModule::WHOLESALE): void
    {
        DB::table('orders')->insert([
            'seller_is' => $sellerIs,
            'seller_id' => $sellerId,
            'business_module' => $module,
            'order_type' => 'default',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
