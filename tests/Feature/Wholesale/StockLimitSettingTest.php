<?php

namespace Tests\Feature\Wholesale;

use App\Contracts\BusinessModuleServiceResolver;
use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\New\Analytics\LowStockConditionResolver;
use App\Services\New\BusinessSettingService as RetailBusinessSettingService;
use App\Services\New\ProductStockReportService as RetailProductStockReportService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\BusinessSettingService;
use Modules\Wholesale\app\Services\ProductStockReportService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class StockLimitSettingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    private const WHOLESALE_STOCK_LIMIT = 50;

    private const RETAIL_STOCK_LIMIT = 10;

    private const CURRENT_STOCK = 30;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->pinBusinessSettings(settings: [
            BusinessSettingService::STOCK_LIMIT_KEY => self::WHOLESALE_STOCK_LIMIT,
            'stock_limit' => self::RETAIL_STOCK_LIMIT,
        ]);
        Cache::flush();
        RequestMemo::flush();
    }

    public function test_the_wholesale_stock_limit_comes_from_the_wholesale_product_settings(): void
    {
        $this->assertSame(self::WHOLESALE_STOCK_LIMIT, $this->app->make(BusinessSettingService::class)->getStockLimit());
    }

    public function test_each_module_answers_its_own_stock_limit_through_the_module_service_resolver(): void
    {
        $resolver = $this->app->make(BusinessModuleServiceResolver::class);

        $this->assertSame(self::RETAIL_STOCK_LIMIT, $this->app->make(RetailBusinessSettingService::class)->getStockLimit());
        $this->assertSame(self::WHOLESALE_STOCK_LIMIT, $resolver->resolve(businessModule: BusinessModule::WHOLESALE, service: RetailBusinessSettingService::class)->getStockLimit());
        $this->assertSame(self::WHOLESALE_STOCK_LIMIT, $this->app->make(LowStockConditionResolver::class)->getModuleStockLimit(businessModule: BusinessModule::WHOLESALE));
        $this->assertSame([BusinessModule::WHOLESALE], array_keys($this->app->make(LowStockConditionResolver::class)->getModuleConditions(businessModule: null)));
        $this->assertSame([], $this->app->make(LowStockConditionResolver::class)->getModuleConditions(businessModule: BusinessModule::RETAIL));
    }

    public function test_the_stock_report_marks_a_product_at_or_below_the_wholesale_stock_limit_as_soon_out_of_stock(): void
    {
        $product = $this->pinStock(reorderLevel: null);

        $this->assertSame(RetailProductStockReportService::STOCK_STATUS_SOON_STOCK_OUT, $this->reportStatus(product: $product));
    }

    public function test_the_stock_report_uses_the_product_re_order_level_before_the_wholesale_stock_limit(): void
    {
        $product = $this->pinStock(reorderLevel: 20);

        $this->assertSame(RetailProductStockReportService::STOCK_STATUS_IN_STOCK, $this->reportStatus(product: $product));
    }

    private function pinStock(?int $reorderLevel): Product
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::WHOLESALE)
                ->where('product_type', 'physical')
                ->whereIn('id', DB::table('products_wholesale')->select('product_id'))
                ->first(),
            'wholesale physical product',
        );

        Product::query()->whereKey($product->id)->update(['current_stock' => self::CURRENT_STOCK]);
        DB::table('products_wholesale')->where('product_id', $product->id)->update(['reorder_level' => $reorderLevel]);

        return $product;
    }

    private function reportStatus(Product $product): ?string
    {
        $rows = $this->app->make(ProductStockReportService::class)->getProductStockList(
            stockLimit: $this->app->make(BusinessSettingService::class)->getStockLimit(),
            dataLimit: 'all',
        );

        return $rows->firstWhere('id', $product->id)['stock_status'] ?? null;
    }
}
