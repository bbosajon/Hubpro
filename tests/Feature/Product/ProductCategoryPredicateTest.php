<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductStockReportService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductCategoryPredicateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CODE_PREFIX = 'CATPRED';

    private const TRANSLATED_KEYWORD = 'zqxcatpredtranslated';

    private const CATEGORY = 900005;

    private const CATEGORY_SUPERSTRING = 1900005;

    private const SUB_CATEGORY = 900007;

    private const SUB_CATEGORY_SUPERSTRING = 1900007;

    private const SUB_SUB_CATEGORY = 900009;

    private const SUB_SUB_CATEGORY_SUPERSTRING = 1900009;

    private const PARENT_CATEGORY = 900001;

    private const PARENT_SUB_CATEGORY = 900003;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();

        $this->seedProducts();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_just_for_you_matches_a_preferred_category_exactly(): void
    {
        $this->assertSame(['TOP', 'SUB'], $this->justForYouCodes([self::CATEGORY, self::SUB_CATEGORY]));
        $this->assertSame(['TOPSUPER', 'SUBSUPER'], $this->justForYouCodes([self::CATEGORY_SUPERSTRING, self::SUB_CATEGORY_SUPERSTRING]));
        $this->assertSame(['TOP'], $this->justForYouCodes([self::CATEGORY]));
        $this->assertSame(['SUBSUPER'], $this->justForYouCodes([self::SUB_CATEGORY_SUPERSTRING]));
    }

    public function test_just_for_you_ignores_the_sub_sub_category_level(): void
    {
        $this->assertSame([], $this->justForYouCodes([self::SUB_SUB_CATEGORY]));
    }

    public function test_just_for_you_with_no_preferred_category_is_unfiltered(): void
    {
        $this->assertSame(array_values($this->categoryLevels()), $this->justForYouCodes([]));
    }

    public function test_category_section_matches_a_category_at_any_level_exactly(): void
    {
        foreach ($this->categoryLevels() as $categoryId => $expectedCode) {
            $this->assertSame([$expectedCode], $this->categorySectionCodes($categoryId), "category {$categoryId}");
        }
    }

    public function test_translated_storefront_search_matches_a_category_at_any_level_exactly(): void
    {
        foreach ($this->categoryLevels() as $categoryId => $expectedCode) {
            $this->assertSame([$expectedCode], $this->translatedSearchCodes((string) $categoryId), "category {$categoryId}");
        }
    }

    public function test_translated_storefront_search_accepts_an_integer_category_id(): void
    {
        $this->assertSame(['TOP'], $this->translatedSearchCodes(self::CATEGORY));
        $this->assertSame(['SUBSUBSUPER'], $this->translatedSearchCodes(self::SUB_SUB_CATEGORY_SUPERSTRING));
    }

    public function test_storefront_name_search_with_a_category_keeps_the_active_and_business_module_scope(): void
    {
        $this->product(suffix: 'SUBINACTIVE', categoryPath: [self::PARENT_CATEGORY, self::SUB_CATEGORY], status: 0);
        $this->product(suffix: 'SUBWHOLESALE', categoryPath: [self::PARENT_CATEGORY, self::SUB_CATEGORY], businessModule: BusinessModule::WHOLESALE);

        $this->assertSame(['SUB'], $this->nameSearchCodes(categoryId: self::SUB_CATEGORY));
    }

    public function test_the_category_ids_json_list_filter_matches_a_category_at_any_level_exactly(): void
    {
        foreach ($this->categoryLevels() as $categoryId => $expectedCode) {
            $this->assertSame([$expectedCode], $this->listFilterCodes($categoryId), "category {$categoryId}");
        }
    }

    public function test_the_stock_report_matches_a_top_level_category_exactly(): void
    {
        $this->assertSame(['TOP'], $this->stockReportCodes(self::CATEGORY));
        $this->assertSame(['TOPSUPER'], $this->stockReportCodes(self::CATEGORY_SUPERSTRING));
        $this->assertSame(['SUB', 'SUBSUPER', 'SUBSUB', 'SUBSUBSUPER'], $this->stockReportCodes(self::PARENT_CATEGORY));
    }

    /**
     * @return array<int, string>
     */
    private function categoryLevels(): array
    {
        return [
            self::CATEGORY => 'TOP',
            self::CATEGORY_SUPERSTRING => 'TOPSUPER',
            self::SUB_CATEGORY => 'SUB',
            self::SUB_CATEGORY_SUPERSTRING => 'SUBSUPER',
            self::SUB_SUB_CATEGORY => 'SUBSUB',
            self::SUB_SUB_CATEGORY_SUPERSTRING => 'SUBSUBSUPER',
        ];
    }

    private function seedProducts(): void
    {
        $this->product('TOP', [self::CATEGORY]);
        $this->product('TOPSUPER', [self::CATEGORY_SUPERSTRING]);
        $this->product('SUB', [self::PARENT_CATEGORY, self::SUB_CATEGORY]);
        $this->product('SUBSUPER', [self::PARENT_CATEGORY, self::SUB_CATEGORY_SUPERSTRING]);
        $this->product('SUBSUB', [self::PARENT_CATEGORY, self::PARENT_SUB_CATEGORY, self::SUB_SUB_CATEGORY]);
        $this->product('SUBSUBSUPER', [self::PARENT_CATEGORY, self::PARENT_SUB_CATEGORY, self::SUB_SUB_CATEGORY_SUPERSTRING]);
    }

    /**
     * @param  array<int, int>  $categoryPath
     */
    private function product(string $suffix, array $categoryPath, int $status = 1, string $businessModule = BusinessModule::RETAIL): Product
    {
        $product = Product::query()->create([
            'business_module' => $businessModule,
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'user_id' => 1,
            'shop_id' => 0,
            'name' => 'Category predicate '.$suffix,
            'slug' => 'category-predicate-'.strtolower($suffix).'-'.uniqid(),
            'code' => self::CODE_PREFIX.$suffix,
            'category_id' => $categoryPath[0],
            'sub_category_id' => $categoryPath[1] ?? null,
            'sub_sub_category_id' => $categoryPath[2] ?? null,
            'category_ids' => json_encode(array_map(
                fn (int $id, int $index): array => ['id' => (string) $id, 'position' => $index + 1],
                $categoryPath,
                array_keys($categoryPath),
            )),
            'unit' => 'pc',
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'details' => 'Category predicate '.$suffix,
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
            'images' => json_encode([]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => $status,
            'request_status' => 1,
        ]);

        DB::table('translations')->insert([
            'translationable_type' => Product::class,
            'translationable_id' => $product->id,
            'locale' => 'bd',
            'key' => 'name',
            'value' => self::TRANSLATED_KEYWORD.' '.$suffix,
        ]);

        return $product;
    }

    /**
     * @param  array<int, int>  $categoryIds
     */
    private function justForYouCodes(array $categoryIds): array
    {
        return $this->ordered($this->productService()->getSectionList(
            section: ProductRetailService::SECTION_JUST_FOR_YOU,
            filters: [ProductRetailService::FILTER_PREFERRED_CATEGORY_IDS => $categoryIds],
            dataLimit: 'all',
        )->pluck('code'));
    }

    private function categorySectionCodes(int $categoryId): array
    {
        return $this->ordered($this->productService()->getSectionList(
            section: ProductRetailService::SECTION_CATEGORY,
            filters: [ProductRetailService::FILTER_CATEGORY_ID => $categoryId],
            dataLimit: 'all',
        )->pluck('code'));
    }

    private function translatedSearchCodes(int|string $categoryId): array
    {
        $translatedMatches = (fn (string $keyword, int|string $categoryId): array => $this->getStorefrontTranslatedMatches(
            keyword: $keyword,
            categoryId: $categoryId,
            limit: 50,
            page: 1,
        ))->call($this->productService(), self::TRANSLATED_KEYWORD, $categoryId);

        return $this->ordered(collect($translatedMatches)->pluck('code'));
    }

    private function nameSearchCodes(int $categoryId): array
    {
        $nameMatches = (fn (int $categoryId): array => $this->getStorefrontNameMatches(
            keyword: 'Category predicate',
            categoryId: $categoryId,
            authorProductIds: [],
            publishingHouseProductIds: [],
            limit: 50,
            page: 1,
        ))->call($this->productService(), $categoryId);

        return $this->ordered(collect($nameMatches)->pluck('code'));
    }

    private function listFilterCodes(int $categoryId): array
    {
        return $this->ordered($this->productService()->getList(
            dataLimit: 'all',
            filters: [ProductRetailService::FILTER_CATEGORY_IDS_JSON => $categoryId],
        )->pluck('code'));
    }

    private function stockReportCodes(int $categoryId): array
    {
        $rows = app(ProductStockReportService::class)->getProductStockList(
            stockLimit: 1,
            categoryId: $categoryId,
            dataLimit: 'all',
        );

        $codes = Product::query()->whereIn('id', collect($rows)->pluck('id'))->pluck('code');

        return $this->ordered($codes);
    }

    private function ordered(Collection $codes): array
    {
        $order = array_flip(array_values($this->categoryLevels()));

        return $codes
            ->filter(fn (?string $code): bool => $code !== null && str_starts_with($code, self::CODE_PREFIX))
            ->map(fn (string $code): string => substr($code, strlen(self::CODE_PREFIX)))
            ->sortBy(fn (string $suffix): int => $order[$suffix] ?? PHP_INT_MAX)
            ->values()
            ->all();
    }

    private function productService(): ProductRetailService
    {
        return app(ProductRetailService::class);
    }
}
