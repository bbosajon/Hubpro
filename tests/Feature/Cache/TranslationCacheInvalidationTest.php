<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\Category;
use App\Models\Product;
use App\Services\New\CategoryService;
use App\Services\New\Language\LanguageService;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService as AuctionProductService;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class TranslationCacheInvalidationTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_saving_a_category_name_in_another_language_rotates_the_catalog_cache(): void
    {
        $category = $this->requireFixture(Category::query()->orderBy('id')->first(), 'category');
        $before = $this->groupRotationCounts();

        $this->categoryTranslations()->saveNames(id: $category->id, data: ['lang' => ['bn'], 'name' => ['নতুন নাম']]);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::CATEGORIES] - $before[CacheGroup::CATEGORIES]);
        $this->assertSame($before[CacheGroup::PRODUCTS], $after[CacheGroup::PRODUCTS]);
    }

    public function test_removing_category_translations_rotates_the_catalog_cache(): void
    {
        $category = $this->requireFixture(Category::query()->orderBy('id')->first(), 'category');
        $before = $this->groupRotationCounts();

        $this->categoryTranslations()->removeNames(id: $category->id, locales: ['bn']);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::CATEGORIES] - $before[CacheGroup::CATEGORIES]);
    }

    public function test_saving_a_category_seo_panel_rotates_the_catalog_cache(): void
    {
        $category = $this->requireFixture(Category::query()->orderBy('id')->first(), 'category');
        $before = $this->groupRotationCounts();

        $this->categoryTranslations()->saveSeo(category: $category, data: ['meta_title' => 'Renamed meta title']);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::CATEGORIES] - $before[CacheGroup::CATEGORIES]);
    }

    public function test_saving_an_auction_product_name_in_another_language_rotates_the_auction_caches(): void
    {
        $auctionProduct = $this->requireFixture(AuctionProduct::query()->withoutGlobalScopes()->orderBy('id')->first(), 'auction product');
        $request = FormRequest::create(uri: '/', method: 'POST', parameters: ['lang' => ['bn'], 'name' => ['নিলাম পণ্য'], 'description' => ['বিবরণ']]);
        $service = app(AuctionProductService::class);
        $before = $this->groupRotationCounts();

        (new ReflectionMethod($service, 'syncProductTranslations'))->invoke($service, $request, $auctionProduct->id);

        $after = $this->groupRotationCounts();

        $this->assertSame(1, $after[CacheGroup::AUCTION] - $before[CacheGroup::AUCTION]);
        $this->assertSame(1, $after[CacheGroup::AUCTION_REPORTS] - $before[CacheGroup::AUCTION_REPORTS]);
        $this->assertSame('নিলাম পণ্য', DB::table('translations')->where([
            'translationable_type' => AuctionProduct::class,
            'translationable_id' => $auctionProduct->id,
            'locale' => 'bn',
            'key' => 'name',
        ])->value('value'));
    }

    public function test_deleting_a_language_rotates_every_cache_group(): void
    {
        $service = app(LanguageService::class);
        $before = $this->groupRotationCounts();

        (new ReflectionMethod($service, 'deleteLocaleTranslationRows'))->invoke($service, 'zz');

        $after = $this->groupRotationCounts();

        foreach (CacheGroup::ALL as $group) {
            $this->assertSame(1, $after[$group] - $before[$group], "Deleting a language must rotate [{$group}].");
        }
    }

    public function test_a_cached_top_list_shows_the_products_current_name(): void
    {
        $product = $this->requireFixture(Product::query()->orderBy('id')->first(), 'product');
        $cachedList = new Collection([unserialize(serialize($product))]);

        DB::table('products')->where('id', $product->id)->update(['name' => 'Renamed after caching']);
        DB::table('translations')
            ->where(['translationable_type' => Product::class, 'translationable_id' => $product->id, 'key' => 'name'])
            ->update(['value' => 'Renamed after caching']);

        $refreshedList = app(ProductRetailService::class)->withCurrentDisplayFields(records: $cachedList);

        $this->assertSame('Renamed after caching', $refreshedList->first()->name);
        $this->assertSame($product->id, $refreshedList->first()->id);
    }

    private function categoryTranslations(): object
    {
        return new class(app(Category::class)) extends CategoryService
        {
            public function saveNames(int $id, array $data): void
            {
                $this->syncTranslations(id: $id, data: $data);
            }

            public function removeNames(int $id, array $locales): void
            {
                $this->deleteLocaleTranslations(id: $id, locales: $locales, fields: ['name']);
            }

            public function saveSeo(Category $category, array $data): void
            {
                $this->syncSeoMetaInfo(model: $category, data: $data);
            }
        };
    }
}
