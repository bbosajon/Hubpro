<?php

namespace Tests\Feature\View;

use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class WebConfigCountCacheTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_cached_counts_equal_the_uncached_counts(): void
    {
        $webConfig = $this->buildWebConfig();
        $productService = $this->app->make(ProductRetailService::class);
        $unattachedDigitalCount = fn ($attachedProductIdQuery): int => $productService->count([
            ProductRetailService::FILTER_ACTIVE => true,
            ProductRetailService::FILTER_EXCLUDE_IDS => $attachedProductIdQuery,
            'product_type' => ProductRetailService::PRODUCT_TYPE_DIGITAL,
        ]);

        $publishingHouseService = $this->app->make(PublishingHouseService::class);

        $this->assertSame(
            $publishingHouseService->getFacetRowsRankedByProducts(unattachedProductCount: $unattachedDigitalCount($publishingHouseService->getAttachedProductIdQuery()))->values()->toArray(),
            $webConfig['publishing_houses']->toArray(),
        );
        $this->assertSame(
            $this->app->make(StockClearanceProductService::class)->count([StockClearanceProductService::FILTER_RUNNING => true]),
            $webConfig['clearance_sale_product_count'],
        );
    }

    public function test_a_warm_build_does_not_count_unattached_digital_or_running_clearance_products(): void
    {
        $this->buildWebConfig();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->buildWebConfig();

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $countQueries = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select count(*) as aggregate from `stock_clearance_products`')
            || (str_starts_with($sql, 'select count(*) as aggregate from `products`') && str_contains($sql, '`product_type` = ?') && str_contains($sql, 'not in'))));

        $this->assertSame([], $countQueries);
    }

    /** @return array<string, mixed> */
    private function buildWebConfig(): array
    {
        $this->app->forgetInstance(WebConfigComposer::class);
        $composer = $this->app->make(WebConfigComposer::class);

        return (new ReflectionMethod($composer, 'build'))->invoke($composer);
    }
}
