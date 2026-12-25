<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class VendorSalesOverviewCatalogTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SOLD_PRODUCT_COUNT = 7;

    private const TOP_PRODUCT_LIMIT = 5;

    private const CATEGORY_LIMIT = 6;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->applyHttpViewSettings();
    }

    public function test_the_overview_names_only_its_top_products_and_groups_every_sold_product_by_category(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $products = Product::query()->withoutGlobalScopes()->where('business_module', BusinessModule::RETAIL)->orderBy('id')->limit(self::SOLD_PRODUCT_COUNT)->get(['id', 'category_id']);
        $this->requireFixture($products->count() === self::SOLD_PRODUCT_COUNT ? $products : null, 'seven retail products');
        $saleDay = now()->subDays(3)->toDateString();
        $this->clearSellerSummaries(sellerId: $seller->id);

        foreach ($products->values() as $rank => $product) {
            DB::table('order_product_daily_summaries')->insert([
                'summary_date' => $saleDay,
                'business_module' => BusinessModule::RETAIL,
                'seller_is' => 'seller',
                'seller_id' => $seller->id,
                'order_status' => 'delivered',
                'product_id' => $product->id,
                'product_name' => null,
                'order_count' => 1,
                'quantity' => $rank + 1,
                'sales' => 100 * ($rank + 1),
                'revenue' => 0,
                'cost' => 0,
            ]);
        }

        $expectedIds = $products->pluck('id')->reverse()->take(self::TOP_PRODUCT_LIMIT)->values()->all();
        $this->actingAs($seller, 'seller')->withSession(['local' => 'en']);
        $expectedNames = array_map(fn (int $id): string => app(ProductAnalyticsService::class)->getCatalogAttributes(productIds: $products->pluck('id')->all())[$id]['name'], $expectedIds);

        DB::enableQueryLog();
        $response = $this->get(route('vendor.analytics.sales', [
            'period' => AnalyticsPeriod::CUSTOM,
            'from' => now()->subDays(10)->toDateString(),
            'to' => now()->subDay()->toDateString(),
            'business_module' => BusinessModule::RETAIL,
        ]))->assertOk();
        $namedCatalogQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with($query['query'], 'select `id`, `name`, `category_id`'));
        DB::disableQueryLog();

        $this->assertSame($expectedNames, array_column($response->viewData('topProducts'), 'name'));
        $this->assertCount(min($products->pluck('category_id')->unique()->count(), self::CATEGORY_LIMIT), $response->viewData('categories'));
        $this->assertTrue($namedCatalogQueries->isNotEmpty());
        $this->assertTrue($namedCatalogQueries->every(fn (array $query): bool => count($query['bindings']) <= self::TOP_PRODUCT_LIMIT));
    }

    private function clearSellerSummaries(int $sellerId): void
    {
        DB::table('order_product_daily_summaries')->where('seller_is', 'seller')->where('seller_id', $sellerId)->delete();
    }
}
