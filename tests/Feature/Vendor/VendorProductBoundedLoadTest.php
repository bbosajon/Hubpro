<?php

namespace Tests\Feature\Vendor;

use App\Http\Controllers\RestAPI\v6\Vendor\ProductStockController;
use App\Http\Controllers\Vendor\Product\ProductController;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\ProductRetail;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorProductBoundedLoadTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    private function sellerWithProducts(): Seller
    {
        $sellerId = Product::query()->withoutGlobalScopes()
            ->where('added_by', ProductRetailService::ADDED_BY_SELLER)
            ->groupBy('user_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('user_id');

        $seller = Seller::query()->find($sellerId);
        $this->assertNotNull($seller);
        Auth::guard('seller')->setUser($seller);

        return $seller;
    }

    private function lowStockCount(Seller $seller): int
    {
        $stockLimit = (int) ($seller->stock_limit <= 0 ? getWebConfig(name: 'stock_limit') : $seller->stock_limit);

        return app(ProductRetailService::class)->getStockLimitList(
            stockLimit: $stockLimit,
            dataLimit: 'all',
            filters: [
                'added_by' => ProductRetailService::ADDED_BY_SELLER,
                'seller_id' => (int) $seller->id,
                'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
                'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            ],
        )->count();
    }

    public function test_web_stock_limit_status_count_matches_the_full_list(): void
    {
        $seller = $this->sellerWithProducts();

        $payload = app(ProductController::class)->getStockLimitStatus(Request::create('/'))->getData(true);

        $expected = app(ProductRetailService::class)->getStockLimitList(
            stockLimit: (int) ($seller->stock_limit <= 0 ? getWebConfig(name: 'stock_limit') : $seller->stock_limit),
            dataLimit: 'all',
            filters: app(ProductRetailService::class)->listFilters(
                state: ProductRetailService::REQUEST_STATE_APPROVED,
                addedBy: ProductRetailService::ADDED_BY_SELLER,
                sellerId: $seller->id,
                catalogFilters: ['product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL],
            ),
        )->count();

        $this->assertSame($expected, $payload['product_count']);
        $this->assertSame($expected === 1 ? 'one_product' : 'multiple_product', $payload['status']);
    }

    public function test_api_stock_limit_status_count_matches_the_full_list(): void
    {
        $seller = $this->sellerWithProducts();
        $request = Request::create('/');
        $request->attributes->set('seller', $seller);

        $payload = app(ProductStockController::class)->getStockLimitStatus($request)->getData(true)['content']['data'];

        $expected = $this->lowStockCount($seller);

        $this->assertSame($expected, $payload['product_count']);
        $this->assertSame($expected === 1 ? 'one_product' : 'multiple_product', $payload['status']);
        $this->assertSame($expected === 1, isset($payload['product']));
    }

    public function test_api_stock_limit_status_returns_the_single_product(): void
    {
        $seller = $this->sellerWithProducts();
        Product::query()->withoutGlobalScopes()
            ->where(['added_by' => ProductRetailService::ADDED_BY_SELLER, 'user_id' => $seller->id])
            ->update(['current_stock' => 1000000]);
        ProductRetail::query()
            ->whereIn('product_id', Product::query()->withoutGlobalScopes()->where(['added_by' => ProductRetailService::ADDED_BY_SELLER, 'user_id' => $seller->id])->select('id'))
            ->update(['variation' => json_encode([]), 'lowest_variation_stock' => null]);
        $product = Product::query()->withoutGlobalScopes()
            ->where(['added_by' => ProductRetailService::ADDED_BY_SELLER, 'user_id' => $seller->id, 'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL, 'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED])
            ->firstOrFail();
        $product->forceFill(['current_stock' => 0])->save();
        $seller->forceFill(['stock_limit' => 1])->save();

        $request = Request::create('/');
        $request->attributes->set('seller', $seller);

        $payload = app(ProductStockController::class)->getStockLimitStatus($request)->getData(true)['content']['data'];

        $this->assertSame('one_product', $payload['status']);
        $this->assertSame(1, $payload['product_count']);
        $this->assertSame($product->id, $payload['product']['id']);
    }

    public function test_search_returns_at_most_twenty_rows(): void
    {
        $this->sellerWithProducts();

        $payload = app(ProductController::class)
            ->getSearchedProductsView(Request::create('/', 'GET', ['searchValue' => '']))
            ->getData(true);

        $this->assertLessThanOrEqual(20, $payload['count']);
    }

    public function test_view_totals_match_the_delivered_order_details(): void
    {
        $seller = $this->sellerWithProducts();
        $product = Product::query()->withoutGlobalScopes()
            ->where(['added_by' => ProductRetailService::ADDED_BY_SELLER, 'user_id' => $seller->id])
            ->firstOrFail();

        $delivered = OrderDetail::query()->where(['product_id' => $product->id, 'delivery_status' => 'delivered']);

        $view = app(ProductController::class)->getView($product->id);

        $data = $view->getData();
        $this->assertEquals($delivered->sum('price'), $data['product']['priceSum']);
        $this->assertEquals($delivered->sum('qty'), $data['product']['total_qty_sold']);
        $this->assertEquals($delivered->sum('discount'), $data['product']['discountSum']);
        $this->assertSame(
            app(ProductRetailService::class)->getList(
                dataLimit: 'all',
                filters: ['added_by' => 'seller', 'seller_id' => $seller->id],
            )->count(),
            $data['totalSellerProducts'],
        );
        $this->assertSame($product->reviews()->count(), $data['product']->reviews_total_count);
        $this->assertFalse($data['product']->relationLoaded('orderDetails'));
        $this->assertFalse($data['product']->relationLoaded('reviews'));
    }
}
