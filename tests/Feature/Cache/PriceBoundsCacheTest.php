<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PriceBoundsCacheTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetGroup(CacheGroup::PRODUCTS);
    }

    public function test_an_inactive_product_does_not_stretch_the_retail_bound(): void
    {
        $productRetailService = app(ProductRetailService::class);

        $baseline = $productRetailService->getCachedPriceBounds();

        $this->createProduct([
            'business_module' => BusinessModule::RETAIL,
            'status' => 0,
            'unit_price' => $baseline['max'] + 100000,
        ]);

        $this->assertSame($baseline['max'], $productRetailService->getCachedPriceBounds()['max']);
    }

    public function test_a_wholesale_product_does_not_stretch_the_retail_bound(): void
    {
        $productRetailService = app(ProductRetailService::class);

        $baseline = $productRetailService->getCachedPriceBounds();

        $this->createProduct([
            'business_module' => BusinessModule::WHOLESALE,
            'status' => 1,
            'unit_price' => $baseline['max'] + 100000,
        ]);

        $this->assertSame($baseline['max'], $productRetailService->getCachedPriceBounds()['max']);
    }

    public function test_a_price_change_through_product_save_is_reflected(): void
    {
        $productRetailService = app(ProductRetailService::class);

        $baseline = $productRetailService->getCachedPriceBounds();
        $newMax = $baseline['max'] + 100000;

        $product = $this->createProduct([
            'business_module' => BusinessModule::RETAIL,
            'status' => 1,
            'unit_price' => $baseline['max'] + 50000,
        ]);

        $this->assertSame((float) ($baseline['max'] + 50000), $productRetailService->getCachedPriceBounds()['max']);

        $product->update(['unit_price' => $newMax]);

        $this->assertSame((float) $newMax, $productRetailService->getCachedPriceBounds()['max']);
    }

    public function test_warm_price_bounds_reads_run_no_queries(): void
    {
        $productRetailService = app(ProductRetailService::class);

        $productRetailService->getCachedPriceBounds();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $productRetailService->getCachedPriceBounds();

        $warmQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $warmQueryCount);
    }

    private function createProduct(array $overrides = []): Product
    {
        $name = 'Price bounds cache '.Str::random(8);

        return Product::create(array_merge([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'shop_id' => 1,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'category_id' => 1,
            'unit' => 'pc',
            'product_type' => 'physical',
            'unit_price' => 10,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'status' => 1,
            'request_status' => 1,
        ], $overrides));
    }
}
