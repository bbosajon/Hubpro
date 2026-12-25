<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class VendorProductSearchWordMatchTest extends TestCase
{
    private const SLUG_PREFIX = 'vendor-word-match-';

    private const SELLER_EMAIL_PREFIX = 'vendor.word.match.';

    private const KEYWORD = 'Kelvarion';

    private const INSIDE_WORD_KEYWORD = 'elvario';

    private int $sellerId = 0;

    private array $activeIds = [];

    private int $inactiveId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->removeFixtures();
        $this->seedFixtures();

        config(['search.driver' => 'fulltext']);
        Cache::flush();
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();

        parent::tearDown();
    }

    public function test_the_pos_search_matches_whole_words_through_the_fulltext_index_and_falls_back_to_like_inside_words(): void
    {
        [$wordMatches, $wordQueries] = $this->logged(fn (): array => $this->posIds(keyword: self::KEYWORD.' Lamp'));
        [$insideWordMatches, $insideWordQueries] = $this->logged(fn (): array => $this->posIds(keyword: self::INSIDE_WORD_KEYWORD));

        $this->assertEqualsCanonicalizing($this->activeIds, $wordMatches);
        $this->assertTrue($this->anyQueryContains(queries: $wordQueries, fragment: 'match (`name`) against'));
        $this->assertEqualsCanonicalizing($this->activeIds, $insideWordMatches);
        $this->assertTrue($this->anyQueryContains(queries: $insideWordQueries, fragment: '`name` like ?'));
    }

    public function test_the_seller_catalogue_search_matches_whole_words_through_the_fulltext_index_and_falls_back_to_like_inside_words(): void
    {
        [$wordMatches, $wordQueries] = $this->logged(fn (): array => $this->catalogueIds(keyword: self::KEYWORD.' Lamp'));
        [$insideWordMatches, $insideWordQueries] = $this->logged(fn (): array => $this->catalogueIds(keyword: self::INSIDE_WORD_KEYWORD));
        $everyOwnProduct = [...$this->activeIds, $this->inactiveId];

        $this->assertEqualsCanonicalizing($everyOwnProduct, $wordMatches);
        $this->assertTrue($this->anyQueryContains(queries: $wordQueries, fragment: 'match (`name`) against'));
        $this->assertEqualsCanonicalizing($everyOwnProduct, $insideWordMatches);
        $this->assertTrue($this->anyQueryContains(queries: $insideWordQueries, fragment: '`name` like ?'));
    }

    private function posIds(string $keyword): array
    {
        return $this->idsOf(app(ProductRetailService::class)->getPosList(sellerId: $this->sellerId, searchValue: $keyword, dataLimit: 10)->items());
    }

    private function catalogueIds(string $keyword): array
    {
        return $this->idsOf(app(ProductRetailService::class)->getSellerCatalogueList(
            sellerId: $this->sellerId,
            filters: [ProductRetailService::FILTER_SEARCH => $keyword],
            dataLimit: 10,
        )->items());
    }

    private function idsOf(array $products): array
    {
        return array_map(fn (object $product): int => (int) $product->id, $products);
    }

    private function logged(callable $search): array
    {
        RequestMemo::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $result = $search();
        $queries = array_column(DB::getQueryLog(), 'query');

        DB::disableQueryLog();

        return [$result, $queries];
    }

    private function anyQueryContains(array $queries, string $fragment): bool
    {
        return array_filter($queries, fn (string $query): bool => str_contains($query, $fragment)) !== [];
    }

    private function seedFixtures(): void
    {
        $this->sellerId = (int) DB::table('sellers')->insertGetId([
            'f_name' => 'Word',
            'l_name' => 'Match',
            'phone' => '+1700'.random_int(1000000, 9999999),
            'email' => self::SELLER_EMAIL_PREFIX.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt(Str::random(32)),
            'status' => 'approved',
            'auth_token' => Str::random(50),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (range(1, 3) as $position) {
            $this->activeIds[] = $this->insertProduct(name: self::KEYWORD.' Lamp '.$position, sellerId: $this->sellerId);
        }

        $this->inactiveId = $this->insertProduct(name: self::KEYWORD.' Lamp hidden', sellerId: $this->sellerId, status: 0);
        $this->insertProduct(name: self::KEYWORD.' Lamp other vendor', sellerId: $this->sellerId + 1);
    }

    private function insertProduct(string $name, int $sellerId, int $status = 1): int
    {
        return DB::table('products')->insertGetId([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'seller',
            'user_id' => $sellerId,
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
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => $status,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function removeFixtures(): void
    {
        DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->delete();
        DB::table('sellers')->where('email', 'like', self::SELLER_EMAIL_PREFIX.'%')->delete();
    }
}
