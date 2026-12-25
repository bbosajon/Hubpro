<?php

namespace Tests\Feature\Category;

use App\Models\Category;
use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class HomeCategoriesApiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const HOME_CATEGORIES_URI = 'api/v6/categories/home';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        RequestMemo::flush();
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        AppCache::forgetAll();

        parent::tearDown();
    }

    public function test_home_categories_answer_with_their_section_products(): void
    {
        $homeCategory = $this->requireFixture(
            Category::query()
                ->where('home_status', 1)
                ->whereHas('product', fn ($product) => $product->active())
                ->first(),
            'home category with an active product',
        );

        $categories = $this->getJson(self::HOME_CATEGORIES_URI)
            ->assertOk()
            ->assertJsonPath('identical_code', config('response.data_fetched.identical_code'))
            ->json('content.data');

        $returnedCategory = collect($categories)->firstWhere('id', $homeCategory->id);

        $this->assertNotNull($returnedCategory, 'The home category with active products is missing.');
        $this->assertNotEmpty($returnedCategory['products'], 'The home category came back without its products.');
    }

    public function test_home_category_products_load_their_retail_details_in_one_query(): void
    {
        $this->requireFixture(
            Category::query()
                ->where('home_status', 1)
                ->whereHas('product', fn ($product) => $product->active())
                ->first(),
            'home category with an active product',
        );

        $retailDetailQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$retailDetailQueries): void {
            if (str_contains($query->sql, '`products_retail`')) {
                $retailDetailQueries++;
            }
        });

        $this->getJson(self::HOME_CATEGORIES_URI)->assertOk();

        $this->assertLessThanOrEqual(1, $retailDetailQueries, 'Section products load their retail details one by one.');
    }

    public function test_home_categories_answer_from_a_warm_cache(): void
    {
        $this->getJson(self::HOME_CATEGORIES_URI)->assertOk();

        RequestMemo::flush();

        $this->getJson(self::HOME_CATEGORIES_URI)->assertOk();
    }
}
