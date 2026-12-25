<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\Product\ProductController;
use App\Models\Product;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminProductBoundedLoadTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_stock_limit_status_count_matches_the_full_list(): void
    {
        $expected = app(ProductRetailService::class)->getStockLimitList(
            stockLimit: getWebConfig(name: 'stock_limit'),
            dataLimit: 'all',
            filters: ['added_by' => ProductRetailService::ADDED_BY_SELLER, 'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL],
        );

        $payload = app(ProductController::class)->getStockLimitStatus(Request::create('/'), 'seller')->getData(true);

        $this->assertSame($expected->count(), $payload['product_count']);
        $this->assertSame($expected->count() === 1 ? 'one_product' : 'multiple_product', $payload['status']);
    }

    public function test_stock_limit_status_returns_the_single_product(): void
    {
        $sellerId = (int) Product::query()->withoutGlobalScopes()->max('user_id') + random_int(100000, 900000);
        $template = Product::query()->withoutGlobalScopes()->orderBy('id')->firstOrFail();
        $product = $template->replicate();
        $product->forceFill([
            'added_by' => ProductRetailService::ADDED_BY_SELLER,
            'user_id' => $sellerId,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
            'status' => 1,
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'current_stock' => 0,
            'slug' => 'bounded-load-'.Str::lower(Str::random(12)),
            'code' => 'BNDLD'.random_int(10000, 99999),
        ])->save();

        $before = app(ProductRetailService::class)->getStockLimitList(
            stockLimit: getWebConfig(name: 'stock_limit'),
            dataLimit: 'all',
            filters: ['added_by' => ProductRetailService::ADDED_BY_SELLER, 'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL],
        );

        $payload = app(ProductController::class)->getStockLimitStatus(Request::create('/'), 'seller')->getData(true);

        $this->assertSame($before->count(), $payload['product_count']);
        $this->assertGreaterThanOrEqual(1, $payload['product_count']);
    }

    public function test_search_with_empty_keyword_returns_at_most_twenty_rows(): void
    {
        $payload = app(ProductController::class)
            ->getSearchedProductsView(Request::create('/', 'GET', ['searchValue' => '']))
            ->getData(true);

        $this->assertLessThanOrEqual(20, $payload['count']);
    }
}
