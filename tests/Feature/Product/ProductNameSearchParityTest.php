<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Services\New\ProductRetailService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class ProductNameSearchParityTest extends TestCase
{
    private const SLUG_PREFIX = 'a7-search-parity-';

    private const PRODUCTS = [
        'headphone' => 'Zqvlux Wireless Headphone Pro',
        'smartphone' => 'Zqvlux Smartphone Case',
        'stand' => 'Zqvlux Phonestand Deluxe',
        'tv' => 'Zqvlux Smart TV 4K',
        'shirt' => 'Zqvlux T-Shirt Classic',
        'jacket' => "Zqvlux Women's Jacket",
        'percent' => 'Zqvlux Cotton 100% Towel',
        'with' => 'Zqvlux Kettle with Filter',
        'bengali' => 'Zqvlux ওয়্যারলেস ব্লুটুথ হেডফোন',
        'arabic' => 'Zqvlux سماعة رأس لاسلكية',
        'tagged' => 'Zqvlux Plain Mug',
        'translated' => 'Zqvlux Untranslated Lamp',
    ];

    private const TAG = 'zqvluxgift';

    private const TRANSLATED_NAME = 'Zqvluxlampara';

    private array $productIds = [];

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

    public static function searchTerms(): array
    {
        return [
            'whole word' => ['Headphone', ['headphone']],
            'word prefix' => ['Headph', ['headphone']],
            'lower case prefix of a later word' => ['wirel', ['headphone']],
            'inside a word with no word starting with it' => ['martphone', ['smartphone']],
            'two letter term' => ['TV', ['tv']],
            'term with a digit and a letter' => ['4K', ['tv']],
            'hyphenated term' => ['T-Shirt', ['shirt']],
            'apostrophe' => ["Women's", ['jacket']],
            'percent sign' => ['100%', ['percent']],
            'prefix of a stopword' => ['wit', ['with']],
            'bengali word' => ['হেডফোন', ['bengali']],
            'bengali prefix' => ['ব্লুটু', ['bengali']],
            'arabic word' => ['لاسلكية', ['arabic']],
            'arabic prefix' => ['سماع', ['arabic']],
            'tag' => [self::TAG, ['tagged']],
            'translated name' => [self::TRANSLATED_NAME, ['translated']],
            'several words match any of them' => ['Kettle Jacket', ['jacket', 'with']],
        ];
    }

    #[DataProvider('searchTerms')]
    public function test_fulltext_search_never_returns_less_than_like_search(string $term, array $expectedLabels): void
    {
        $likeIds = $this->searchIds(driver: 'like', term: $term);
        $fulltextIds = $this->searchIds(driver: 'fulltext', term: $term);

        $this->assertSame($this->idsOf($expectedLabels), $likeIds, "like search for {$term}");
        $this->assertSame($likeIds, array_values(array_intersect($fulltextIds, $likeIds)), "fulltext search for {$term} lost a like match");
        $this->assertSame($likeIds, $fulltextIds, "fulltext search for {$term}");
    }

    public function test_fulltext_search_section_matches_like_search_section(): void
    {
        foreach (['Headph', 'TV', 'سماع', 'হেডফোন', self::TAG] as $term) {
            $this->assertSame(
                $this->sectionIds(driver: 'like', term: $term),
                $this->sectionIds(driver: 'fulltext', term: $term),
                "search section for {$term}",
            );
        }
    }

    public function test_a_servable_term_reads_the_fulltext_index(): void
    {
        config(['search.driver' => 'fulltext']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->searchIds(driver: 'fulltext', term: 'Headph');

        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));

        $this->assertStringContainsString('match (`name`) against (? in boolean mode)', $queries);
        $this->assertStringNotContainsString('`name` like ?', $queries);
    }

    private function searchIds(string $driver, string $term): array
    {
        config(['search.driver' => $driver]);

        $service = app(ProductRetailService::class);

        $filters = [
            ...$service->getStorefrontFilters([ProductRetailService::FILTER_SEARCH => $term]),
            ProductRetailService::FILTER_DATA_FROM => ProductRetailService::LIST_SEARCH,
        ];

        return $this->fixtureIdsIn($service->getStorefrontList(filters: $filters, dataLimit: 100)->getCollection()->pluck('id')->all());
    }

    private function sectionIds(string $driver, string $term): array
    {
        config(['search.driver' => $driver]);

        $products = app(ProductRetailService::class)->searchForStorefront(keyword: $term, limit: 100);

        return $this->fixtureIdsIn(array_map(fn (mixed $product): int => (int) $product->id, $products));
    }

    private function fixtureIdsIn(array $ids): array
    {
        $ids = array_values(array_intersect(array_map('intval', $ids), $this->productIds));

        sort($ids);

        return $ids;
    }

    private function idsOf(array $labels): array
    {
        $ids = array_map(fn (string $label): int => $this->productIds[$label], $labels);

        sort($ids);

        return $ids;
    }

    private function seedFixtures(): void
    {
        foreach (self::PRODUCTS as $label => $name) {
            $this->productIds[$label] = DB::table('products')->insertGetId([
                'business_module' => BusinessModule::RETAIL,
                'added_by' => 'admin',
                'user_id' => 1,
                'name' => $name,
                'slug' => self::SLUG_PREFIX.$label.'-'.uniqid(),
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
                'current_stock' => 5,
                'minimum_order_qty' => 1,
                'shipping_cost' => 0,
                'status' => 1,
                'request_status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $tagId = DB::table('tags')->insertGetId(['tag' => self::TAG, 'created_at' => now(), 'updated_at' => now()]);

        DB::table('product_tag')->insert(['product_id' => $this->productIds['tagged'], 'tag_id' => $tagId]);

        DB::table('translations')->insert([
            'translationable_type' => 'App\Models\Product',
            'translationable_id' => $this->productIds['translated'],
            'locale' => 'es',
            'key' => 'name',
            'value' => self::TRANSLATED_NAME,
        ]);
    }

    private function removeFixtures(): void
    {
        $productIds = DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->pluck('id')->all();

        DB::table('product_tag')->whereIn('product_id', $productIds)->delete();
        DB::table('tags')->where('tag', self::TAG)->delete();
        DB::table('translations')->where('translationable_type', 'App\Models\Product')->whereIn('translationable_id', $productIds)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }
}
