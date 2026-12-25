<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\RestockProduct;
use App\Services\New\ProductService;
use App\Services\New\RestockProductService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\RestockProductService as WholesaleRestockProductService;
use Tests\TestCase;

class RestockModuleScopeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_each_module_lists_the_same_restock_rows_as_the_former_has_or_has_no_product_rule(): void
    {
        $this->alignStoredModulesWithProducts();
        $createdIds = [
            $this->insertRestockRequest(productId: $this->insertProduct(module: BusinessModule::RETAIL), module: BusinessModule::RETAIL),
            $this->insertRestockRequest(productId: $this->insertProduct(module: BusinessModule::WHOLESALE), module: BusinessModule::WHOLESALE),
            $this->insertRestockRequest(productId: (int) DB::table('products')->max('id') + 1000, module: BusinessModule::RETAIL),
        ];

        foreach ([BusinessModule::RETAIL => RestockProductService::class, BusinessModule::WHOLESALE => WholesaleRestockProductService::class] as $module => $serviceClass) {
            $service = app($serviceClass);
            $expectedIds = $this->formerScopeIds(module: $module);
            $listedIds = $service->getList(dataLimit: 'all')->pluck('id')->map(intval(...))->sort()->values()->all();

            $this->assertSame($expectedIds, $listedIds, $module.' restock list changed');
            $this->assertSame(count($expectedIds), $service->count());
        }

        $retailIds = app(RestockProductService::class)->getList(dataLimit: 'all')->pluck('id')->map(intval(...))->all();
        $wholesaleIds = app(WholesaleRestockProductService::class)->getList(dataLimit: 'all')->pluck('id')->map(intval(...))->all();

        $this->assertContains($createdIds[0], $retailIds);
        $this->assertNotContains($createdIds[1], $retailIds);
        $this->assertContains($createdIds[2], $retailIds);
        $this->assertSame([$createdIds[1]], array_values(array_intersect($createdIds, $wholesaleIds)));
    }

    public function test_the_module_scope_reads_the_stored_module_without_touching_products(): void
    {
        foreach ([RestockProductService::class, WholesaleRestockProductService::class] as $serviceClass) {
            DB::enableQueryLog();
            app($serviceClass)->count();
            $sql = (string) collect(DB::getQueryLog())->pluck('query')->last();
            DB::flushQueryLog();
            DB::disableQueryLog();

            $this->assertSame(0, substr_count($sql, 'from `products`'), $serviceClass);
            $this->assertStringContainsString('`restock_products`.`business_module` = ?', $sql);
        }
    }

    public function test_owner_filters_list_the_same_rows_as_the_former_exists_rule(): void
    {
        $this->alignStoredModulesWithProducts();
        $sellerId = (int) DB::table('sellers')->value('id');
        $inHouseId = $this->insertRestockRequest(productId: $this->insertProduct(module: BusinessModule::RETAIL), module: BusinessModule::RETAIL);
        $sellerProductId = $this->insertProduct(module: BusinessModule::RETAIL, addedBy: ProductService::ADDED_BY_SELLER, userId: $sellerId);
        $sellerRequestId = $this->insertRestockRequest(productId: $sellerProductId, module: BusinessModule::RETAIL);
        $service = app(RestockProductService::class);

        foreach ([
            [RestockProductService::FILTER_ADDED_BY => RestockProductService::ADDED_BY_IN_HOUSE],
            [RestockProductService::FILTER_ADDED_BY => ProductService::ADDED_BY_SELLER, RestockProductService::FILTER_SELLER_ID => 'all'],
            [RestockProductService::FILTER_ADDED_BY => ProductService::ADDED_BY_SELLER, RestockProductService::FILTER_SELLER_ID => $sellerId],
            [RestockProductService::FILTER_SELLER_ID => $sellerId],
        ] as $filters) {
            $listedIds = $service->getList(dataLimit: 'all', filters: $filters)->pluck('id')->map(intval(...))->sort()->values()->all();

            $this->assertSame($this->formerScopeIds(module: BusinessModule::RETAIL, filters: $filters), $listedIds, json_encode($filters));
        }

        $inHouseIds = $service->getList(dataLimit: 'all', filters: [RestockProductService::FILTER_ADDED_BY => RestockProductService::ADDED_BY_IN_HOUSE])->pluck('id')->all();
        $sellerIds = $service->getList(dataLimit: 'all', filters: [RestockProductService::FILTER_SELLER_ID => $sellerId])->pluck('id')->all();

        $this->assertContains($inHouseId, $inHouseIds);
        $this->assertNotContains($sellerRequestId, $inHouseIds);
        $this->assertContains($sellerRequestId, $sellerIds);
    }

    public function test_each_module_stamps_its_own_module_on_a_new_restock_request(): void
    {
        $retailRequest = app(RestockProductService::class)->firstOrCreateForVariant(productId: $this->insertProduct(module: BusinessModule::RETAIL), variant: 'Red');
        $wholesaleRequest = app(WholesaleRestockProductService::class)->firstOrCreateForVariant(productId: $this->insertProduct(module: BusinessModule::WHOLESALE), variant: 'Red');

        $this->assertSame(BusinessModule::RETAIL, DB::table('restock_products')->where('id', $retailRequest->id)->value('business_module'));
        $this->assertSame(BusinessModule::WHOLESALE, DB::table('restock_products')->where('id', $wholesaleRequest->id)->value('business_module'));
    }

    public function test_a_deleted_wholesale_product_leaves_its_requests_in_the_retail_list_as_before(): void
    {
        $productId = $this->insertProduct(module: BusinessModule::WHOLESALE);
        $requestId = $this->insertRestockRequest(productId: $productId, module: BusinessModule::WHOLESALE);
        $wholesaleService = app(WholesaleRestockProductService::class);

        $this->assertSame(1, $wholesaleService->moveDeletedProductRequestsToRetail(productId: $productId));
        DB::table('products')->where('id', $productId)->delete();

        $this->assertContains($requestId, $this->formerScopeIds(module: BusinessModule::RETAIL));
        $this->assertContains($requestId, app(RestockProductService::class)->getList(dataLimit: 'all')->pluck('id')->all());
        $this->assertNotContains($requestId, $wholesaleService->getList(dataLimit: 'all')->pluck('id')->all());
    }

    public function test_the_wholesale_delete_routes_move_restock_requests_before_deleting_the_product(): void
    {
        foreach ([
            'Modules/Wholesale/app/Http/Controllers/Admin/Products/ProductController.php',
            'Modules/Wholesale/app/Http/Controllers/Vendor/Products/ProductController.php',
            'Modules/Wholesale/app/Http/Controllers/RestAPI/v6/Vendor/ProductController.php',
        ] as $controllerPath) {
            $source = (string) file_get_contents(base_path($controllerPath));
            $movePosition = strpos($source, 'restockProductService->moveDeletedProductRequestsToRetail(productId: $productId)');
            $deletePosition = strpos($source, 'productService->delete(id: $productId)');

            $this->assertNotFalse($movePosition, $controllerPath);
            $this->assertNotFalse($deletePosition, $controllerPath);
            $this->assertLessThan($deletePosition, $movePosition, $controllerPath);
        }
    }

    private function alignStoredModulesWithProducts(): void
    {
        DB::table('restock_products')
            ->join('products', 'products.id', '=', 'restock_products.product_id')
            ->whereColumn('restock_products.business_module', '!=', 'products.business_module')
            ->update(['restock_products.business_module' => DB::raw('`products`.`business_module`')]);
    }

    private function formerScopeIds(string $module, array $filters = []): array
    {
        $addedBy = $filters[RestockProductService::FILTER_ADDED_BY] ?? null;
        $sellerId = $filters[RestockProductService::FILTER_SELLER_ID] ?? null;

        return RestockProduct::query()
            ->where(function (Builder $restock) use ($module): void {
                $restock->whereHas('product', fn (Builder $product) => $product->businessModule($module));

                if ($module === BusinessModule::RETAIL) {
                    $restock->orWhereDoesntHave('product');
                }
            })
            ->when($addedBy !== null, fn (Builder $builder) => $builder->whereHas(
                'product',
                fn (Builder $product) => $addedBy === RestockProductService::ADDED_BY_IN_HOUSE
                    ? $product->where('added_by', ProductService::ADDED_BY_ADMIN)
                    : $product->where('added_by', ProductService::ADDED_BY_SELLER)
                        ->when($sellerId !== 'all', fn (Builder $scoped) => $scoped->where('user_id', $sellerId)),
            ))
            ->when($addedBy === null && $sellerId !== null, fn (Builder $builder) => $builder->whereHas(
                'product',
                fn (Builder $product) => $product->where('added_by', ProductService::ADDED_BY_SELLER)->where('user_id', $sellerId),
            ))
            ->pluck('id')
            ->map(intval(...))
            ->sort()
            ->values()
            ->all();
    }

    private function insertRestockRequest(int $productId, string $module): int
    {
        return DB::table('restock_products')->insertGetId([
            'product_id' => $productId,
            'business_module' => $module,
            'variant' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertProduct(string $module, string $addedBy = ProductService::ADDED_BY_ADMIN, int $userId = 1): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => $module,
            'added_by' => $addedBy,
            'user_id' => $userId,
            'name' => 'Restock scope '.uniqid(),
            'slug' => 'restock-scope-'.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 0,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
