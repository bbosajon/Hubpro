<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Library\CappedTotalPaginator;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class KeywordListLimitTest extends TestCase
{
    private const SLUG_PREFIX = 'wholesale-keyword-limit-';

    private const KEYWORD = 'Brenvaxil';

    private const VISIBLE_MATCHES = 6;

    private const PAGE_SIZE = 3;

    private array $visibleIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeFixtures();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();

        parent::tearDown();
    }

    public function test_a_shopper_keyword_list_pages_through_the_limit_and_marks_the_total_capped(): void
    {
        $this->useMatchLimit(limit: 4);

        $pages = array_map(fn (int $page): LengthAwarePaginator => $this->shopperPage(page: $page), [1, 2, 3]);
        $ids = [...$this->idsOf($pages[0]), ...$this->idsOf($pages[1])];

        $this->assertInstanceOf(CappedTotalPaginator::class, $pages[0]);
        $this->assertSame(4, $pages[0]->total());
        $this->assertTrue($pages[0]->isTotalCapped());
        $this->assertSame('4+', formatListTotal($pages[0]));
        $this->assertCount(4, array_unique($ids));
        $this->assertSame([], array_diff($ids, $this->visibleIds));
        $this->assertSame([], $this->idsOf($pages[2]));
    }

    public function test_a_shopper_keyword_list_at_the_limit_keeps_its_exact_total(): void
    {
        $this->useMatchLimit(limit: self::VISIBLE_MATCHES);

        $first = $this->shopperPage(page: 1);

        $this->assertSame(self::VISIBLE_MATCHES, $first->total());
        $this->assertFalse($first->isTotalCapped());
        $this->assertEqualsCanonicalizing($this->visibleIds, [...$this->idsOf($first), ...$this->idsOf($this->shopperPage(page: 2))]);
    }

    public function test_asking_a_shopper_keyword_list_for_every_match_returns_at_most_the_limit(): void
    {
        $this->useMatchLimit(limit: 4);

        $matches = app(ProductWholesaleService::class)->getList(
            searchValue: self::KEYWORD,
            dataLimit: 'all',
            filters: [ProductWholesaleService::FILTER_ACTIVE => true],
        );

        $this->assertCount(4, $matches);
        $this->assertSame([], array_diff($matches->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(), $this->visibleIds));
    }

    public function test_a_panel_keyword_list_keeps_its_exact_total_above_the_limit(): void
    {
        $this->useMatchLimit(limit: 2);

        $panelList = app(ProductWholesaleService::class)->getList(searchValue: self::KEYWORD, dataLimit: self::PAGE_SIZE);

        $this->assertNotInstanceOf(CappedTotalPaginator::class, $panelList);
        $this->assertSame(self::VISIBLE_MATCHES + 1, $panelList->total());
    }

    public function test_the_wholesale_api_lists_flag_the_capped_total(): void
    {
        $this->useMatchLimit(limit: 4);

        foreach (['api/v6/wholesale/products', 'api/v6/wholesale/products/suggestions'] as $endpoint) {
            $this->getJson($endpoint.'?name='.self::KEYWORD)
                ->assertOk()
                ->assertJsonPath('content.pagination.total', 4)
                ->assertJsonPath('content.is_total_capped', true);
        }
    }

    private function useMatchLimit(int $limit): void
    {
        config(['product.keyword_match_limit' => $limit, 'search.driver' => 'fulltext']);
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    private function shopperPage(int $page): LengthAwarePaginator
    {
        return app(ProductWholesaleService::class)->getList(
            searchValue: self::KEYWORD,
            dataLimit: self::PAGE_SIZE,
            page: $page,
            filters: [ProductWholesaleService::FILTER_ACTIVE => true],
        );
    }

    private function idsOf(LengthAwarePaginator $page): array
    {
        return $page->getCollection()->map(fn (object $product): int => (int) $product->id)->all();
    }

    private function seedFixtures(): void
    {
        foreach (range(1, self::VISIBLE_MATCHES) as $position) {
            $this->visibleIds[] = $this->insertProduct(name: self::KEYWORD.' Crate '.$position);
        }

        $this->insertProduct(name: self::KEYWORD.' Crate hidden', status: 0);
    }

    private function insertProduct(string $name, int $status = 1): int
    {
        $productId = DB::table('products')->insertGetId([
            'business_module' => BusinessModule::WHOLESALE,
            'added_by' => 'admin',
            'user_id' => 1,
            'name' => $name,
            'slug' => self::SLUG_PREFIX.uniqid(),
            'product_type' => 'physical',
            'category_ids' => json_encode([]),
            'category_id' => 0,
            'brand_id' => null,
            'unit' => 'pc',
            'images' => json_encode([]),
            'colors' => json_encode([]),
            'attributes' => json_encode([]),
            'choice_options' => json_encode([]),
            'unit_price' => 10,
            'discounted_unit_price' => 10,
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'current_stock' => 50,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => $status,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_wholesale')->insert(['product_id' => $productId, 'created_at' => now(), 'updated_at' => now()]);

        return $productId;
    }

    private function removeFixtures(): void
    {
        $productIds = DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->pluck('id')->all();

        DB::table('products_wholesale')->whereIn('product_id', $productIds)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }
}
