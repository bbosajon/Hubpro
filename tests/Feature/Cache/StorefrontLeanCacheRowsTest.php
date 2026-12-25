<?php

namespace Tests\Feature\Cache;

use App\Models\PublishingHouse;
use App\Services\New\CategoryService;
use App\Services\New\Deal\FlashDealService;
use App\Services\New\ProductRetailService;
use App\Services\New\PublishingHouseService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Fluent;
use Tests\TestCase;

class StorefrontLeanCacheRowsTest extends TestCase
{
    use DatabaseTransactions;

    private const HEADER_CATEGORY_LIMIT = 11;

    private const FLASH_DEAL_PAGE_SIZE = 10;

    private const UNATTACHED_DIGITAL_COUNT = 3;

    private const PUBLISHING_HOUSE_ROW_FIELDS = ['id', 'name', 'publishing_house_products_count'];

    private const CATEGORY_NODE_FIELDS = ['id', 'name', 'slug', 'icon_full_url'];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_publishing_house_rows_hold_no_models_and_equal_the_ranked_models_in_order(): void
    {
        PublishingHouse::query()->create(['name' => 'Lean Rows Press '.uniqid()]);
        PublishingHouse::query()->create(['name' => 'Lean Rows House '.uniqid()]);
        $service = $this->app->make(PublishingHouseService::class);

        $expected = $service->getCachedListRankedByProducts(unattachedProductCount: self::UNATTACHED_DIGITAL_COUNT)
            ->map(fn (Model $row): array => $this->publishingHouseFields(row: $row))
            ->values()
            ->all();

        $service->getCachedFacetRowsRankedByProducts();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $rows = $service->getCachedFacetRowsRankedByProducts(unattachedProductCount: self::UNATTACHED_DIGITAL_COUNT);

        $warmQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertGreaterThanOrEqual(3, $rows->count());
        $this->assertContainsOnlyInstancesOf(Fluent::class, $rows);
        $this->assertSame($expected, $rows->map(fn (Fluent $row): array => $this->publishingHouseFields(row: $row))->all());
        $this->assertSame(PublishingHouseService::UNKNOWN_ID, $rows->last()['id']);
        $this->assertSame(0, $warmQueries);
    }

    public function test_header_categories_hold_no_models_and_equal_the_category_tree(): void
    {
        $service = $this->app->make(CategoryService::class);

        $expected = $this->categoryFields(nodes: $service->getList(
            dataLimit: self::HEADER_CATEGORY_LIMIT,
            page: 1,
            relations: ['childes.childes'],
            sortBy: CategoryService::SORT_LIST_PRIORITY,
            position: CategoryService::POSITION_CATEGORY,
        )->getCollection());

        $service->getCachedHeaderList(limit: self::HEADER_CATEGORY_LIMIT);
        $header = $service->getCachedHeaderList(limit: self::HEADER_CATEGORY_LIMIT);

        $this->assertNotEmpty($expected);
        $this->assertSame([], $this->modelsIn(nodes: $header));
        $this->assertSame($expected, $this->categoryFields(nodes: $header));
    }

    public function test_flash_deal_page_ids_equal_the_first_page_of_the_flash_deal_list(): void
    {
        $deal = $this->app->make(FlashDealService::class)->getCachedRunningDeals()->first();

        if ($deal === null) {
            $this->markTestSkipped('No running flash deal in the test database.');
        }

        $productService = $this->app->make(ProductRetailService::class);
        $expected = collect($productService->getList(
            dataLimit: self::FLASH_DEAL_PAGE_SIZE,
            relations: ['compareList', 'clearanceSale', 'seller.shop', 'rating', 'reviews'],
            withCount: ['orderDetails', 'reviews'],
            filters: [
                ProductRetailService::FILTER_ACTIVE => true,
                ProductRetailService::FILTER_FLASH_DEAL => $deal->id,
            ],
            sortBy: FlashDealService::PRIORITY_TYPE,
        )->items())->map(fn (Model $product): int => (int) $product->id)->all();

        $pageIds = $productService->getCachedFlashDealPageIds(dealId: (int) $deal->id, limit: self::FLASH_DEAL_PAGE_SIZE, sortBy: FlashDealService::PRIORITY_TYPE);

        $this->assertSame($expected, $pageIds);
        $this->assertSame($pageIds, $productService->getCachedFlashDealPageIds(dealId: (int) $deal->id, limit: self::FLASH_DEAL_PAGE_SIZE, sortBy: FlashDealService::PRIORITY_TYPE));
    }

    /** @return array<string, mixed> */
    private function publishingHouseFields(mixed $row): array
    {
        return array_combine(self::PUBLISHING_HOUSE_ROW_FIELDS, array_map(fn (string $field) => $row[$field], self::PUBLISHING_HOUSE_ROW_FIELDS));
    }

    /** @return array<int, array<string, mixed>> */
    private function categoryFields(Collection $nodes): array
    {
        return $nodes->map(fn ($node): array => [
            ...array_combine(self::CATEGORY_NODE_FIELDS, array_map(fn (string $field) => $node->{$field}, self::CATEGORY_NODE_FIELDS)),
            'childes' => $this->categoryFields(nodes: $node->childes ?? new Collection),
        ])->values()->all();
    }

    /** @return array<int, class-string> */
    private function modelsIn(Collection $nodes): array
    {
        return $nodes->flatMap(fn ($node): array => [
            ...($node instanceof Model ? [$node::class] : []),
            ...$this->modelsIn(nodes: $node->childes ?? new Collection),
        ])->all();
    }
}
