<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\ProductRetailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductRelatedListTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const RELATED_INDEX = 'idx_products_category_ids_module_owner';

    private const GROUP_SIZE = 14;

    private Product $product;

    private string $categoryIds;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        AppCache::forgetAll();

        $activeIds = Product::query()->withoutGlobalScopes()->active()->where('business_module', BusinessModule::RETAIL)->orderBy('id')->pluck('id');
        $groupIds = $this->requireFixture(
            $activeIds->count() >= self::GROUP_SIZE + 1 ? $activeIds->take(self::GROUP_SIZE + 1)->all() : null,
            (self::GROUP_SIZE + 1).' active retail products',
        );

        $this->product = Product::query()->withoutGlobalScopes()->findOrFail($groupIds[0]);
        $this->categoryIds = json_encode([['id' => '990001', 'position' => 1], ['id' => '990002', 'position' => 2]]);

        DB::table('products')->whereIn('id', $groupIds)->update([
            'category_ids' => $this->categoryIds,
            'category_id' => 990001,
            'sub_category_id' => 990002,
            'sub_sub_category_id' => null,
        ]);
        DB::table('products')->where('id', $groupIds[self::GROUP_SIZE])->update([
            'category_ids' => str_replace(['":', ','], ['": ', ', '], $this->categoryIds),
        ]);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    #[Test]
    public function related_products_are_the_first_matches_of_the_unordered_category_ids_query_in_owner_order(): void
    {
        $oldQueryMatches = Product::query()->withoutGlobalScopes()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('category_ids', $this->categoryIds)
            ->whereNotIn('id', [$this->product->id])
            ->get(['id', 'added_by', 'user_id']);

        $expectedIds = $oldQueryMatches
            ->sort(fn (Product $first, Product $second): int => [(string) $first->added_by, (int) $first->user_id, $first->id] <=> [(string) $second->added_by, (int) $second->user_id, $second->id])
            ->pluck('id')
            ->take(ProductRetailService::RELATED_LIMIT)
            ->values()
            ->all();

        $this->assertCount(ProductRetailService::RELATED_LIMIT, $expectedIds);

        $response = $this->getJson('api/v6/products/'.$this->product->slug.'/related', ['lang' => 'en'])->assertOk();

        $this->assertSame($expectedIds, array_map(intval(...), array_column($response->json('content.data'), 'id')));
    }

    #[Test]
    public function a_product_whose_category_ids_text_differs_is_not_related_even_with_the_same_category_path(): void
    {
        $differentlyFormatted = Product::query()->withoutGlobalScopes()->where('category_ids', '!=', $this->categoryIds)->where('category_id', 990001)->value('id');

        $related = app(ProductRetailService::class)->getSectionList(section: ProductRetailService::SECTION_RELATED, filters: [
            ProductRetailService::FILTER_EXACT_CATEGORY_IDS => $this->categoryIds,
            ProductRetailService::FILTER_EXCLUDE_IDS => [$this->product->id],
        ]);

        $this->assertNotNull($differentlyFormatted);
        $this->assertNotContains($differentlyFormatted, $related->pluck('id')->all());
    }

    #[Test]
    public function the_related_query_reads_the_category_ids_index_in_owner_order(): void
    {
        $this->assertTrue(Schema::hasIndex('products', self::RELATED_INDEX));

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        app(ProductRetailService::class)->getSectionList(section: ProductRetailService::SECTION_RELATED, filters: [
            ProductRetailService::FILTER_EXACT_CATEGORY_IDS => $this->categoryIds,
            ProductRetailService::FILTER_EXCLUDE_IDS => [$this->product->id],
        ]);

        $relatedQuery = collect($queries)->first(fn (string $sql): bool => str_contains($sql, '`category_ids` = ?'));

        $this->assertNotNull($relatedQuery);
        $this->assertStringContainsString('order by `products`.`added_by` asc, `products`.`user_id` asc, `products`.`id` asc limit '.ProductRetailService::RELATED_LIMIT, $relatedQuery);
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select * from `reviews`'))));
    }
}
