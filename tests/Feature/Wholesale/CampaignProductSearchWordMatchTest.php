<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Services\Cache\AppCache;
use App\Services\New\ShopService;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
class CampaignProductSearchWordMatchTest extends TestCase
{
    private const SLUG_PREFIX = 'wholesale-word-match-';

    private const KEYWORD = 'Quorvanix';

    private const INSIDE_WORD_KEYWORD = 'orvani';

    private array $eligibleIds = [];

    private array $productIds = [];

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

    public function test_the_campaign_product_picker_matches_whole_words_through_the_fulltext_index_and_falls_back_to_like_inside_words(): void
    {
        [$wordMatches, $wordQueries] = $this->logged(fn (): array => $this->eligibleIds(keyword: self::KEYWORD.' Crate'));
        [$insideWordMatches, $insideWordQueries] = $this->logged(fn (): array => $this->eligibleIds(keyword: self::INSIDE_WORD_KEYWORD));

        $this->assertEqualsCanonicalizing($this->eligibleIds, $wordMatches);
        $this->assertTrue($this->anyQueryContains(queries: $wordQueries, fragment: 'match (`name`) against'));
        $this->assertEqualsCanonicalizing($this->eligibleIds, $insideWordMatches);
        $this->assertTrue($this->anyQueryContains(queries: $insideWordQueries, fragment: '`name` like ?'));
    }

    public function test_the_assistant_campaign_list_matches_whole_words_through_the_fulltext_index(): void
    {
        [$matches, $queries] = $this->logged(fn (): array => array_map(
            fn (object $product): int => (int) $product->id,
            app(ProductWholesaleService::class)->getAssistantCampaignList(keyword: self::KEYWORD.' Crate', limit: 10, productIds: $this->productIds),
        ));

        $this->assertEqualsCanonicalizing($this->productIds, $matches);
        $this->assertTrue($this->anyQueryContains(queries: $queries, fragment: 'match (`name`) against'));
    }

    private function eligibleIds(string $keyword): array
    {
        return app(ProductWholesaleService::class)
            ->getCampaignEligibleList(sellerId: ShopService::IN_HOUSE_ID, searchValue: $keyword, dataLimit: 10)
            ->getCollection()
            ->map(fn (object $product): int => (int) $product->id)
            ->all();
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
        foreach (range(1, 3) as $position) {
            $this->eligibleIds[] = $this->productIds[] = $this->insertProduct(name: self::KEYWORD.' Crate '.$position, isCampaignEligible: true);
        }

        $this->productIds[] = $this->insertProduct(name: self::KEYWORD.' Crate not eligible', isCampaignEligible: false);
    }

    private function insertProduct(string $name, bool $isCampaignEligible): int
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
            'status' => 1,
            'request_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_wholesale')->insert([
            'product_id' => $productId,
            'campaign_eligible' => $isCampaignEligible,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $productId;
    }

    private function removeFixtures(): void
    {
        $productIds = DB::table('products')->where('slug', 'like', self::SLUG_PREFIX.'%')->pluck('id')->all();

        DB::table('products_wholesale')->whereIn('product_id', $productIds)->delete();
        DB::table('products')->whereIn('id', $productIds)->delete();
    }
}
