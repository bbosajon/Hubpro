<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Http\Resources\V6\Vendor\BrandResource;
use App\Http\Resources\V6\Vendor\CategoryResource;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Seller;
use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorCatalogueListTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private Seller $seller;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        RequestMemo::flush();
        $this->seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'approved seller with an API token');
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_the_category_tree_without_paging_matches_the_tree_resource(): void
    {
        app()->setLocale('en');
        $expected = json_decode(json_encode(CategoryResource::collection(app(CategoryService::class)->getTree(withProductCounts: true))->resolve()), true);

        foreach ([1, 2] as $attempt) {
            $content = $this->vendorGet(uri: 'api/v6/seller/categories')->json('content');

            $this->assertSame($expected, $content['data'], 'attempt '.$attempt);
            $this->assertArrayNotHasKey('pagination', $content);
        }
    }

    public function test_the_brand_list_without_paging_matches_the_brand_resource(): void
    {
        $expected = $this->expectedBrandRows();

        foreach ([1, 2] as $attempt) {
            $content = $this->vendorGet(uri: 'api/v6/seller/brands')->json('content');

            $this->assertSame($expected, $content['data'], 'attempt '.$attempt);
            $this->assertArrayNotHasKey('pagination', $content);
        }
    }

    public function test_a_limit_and_offset_page_the_brand_list(): void
    {
        $this->insertBrand(name: 'Paged brand one');
        $this->insertBrand(name: 'Paged brand two');
        $expected = $this->expectedBrandRows();

        $content = $this->vendorGet(uri: 'api/v6/seller/brands?limit=2&offset=2')->json('content');

        $this->assertSame(array_slice($expected, 2, 2), $content['data']);
        $this->assertSame(['current_page' => 2, 'last_page' => (int) ceil(count($expected) / 2), 'per_page' => 2, 'total' => count($expected), 'from' => 3, 'to' => min(4, count($expected))], $content['pagination']);
    }

    public function test_a_search_narrows_the_brand_list_to_matching_names(): void
    {
        $brandId = $this->insertBrand(name: 'Zebra Catalogue '.Str::upper(Str::random(5)));

        $content = $this->vendorGet(uri: 'api/v6/seller/brands?search=zebra catalogue')->json('content');

        $this->assertSame([$brandId], array_column($content['data'], 'id'));
        $this->assertSame(['search' => 'zebra catalogue'], $content['params']);
        $this->assertSame(1, $content['pagination']['total']);
    }

    public function test_a_written_brand_reaches_the_next_brand_list(): void
    {
        $this->vendorGet(uri: 'api/v6/seller/brands');

        $brand = Brand::query()->create(['name' => 'Fresh catalogue brand', 'slug' => 'fresh-catalogue-brand-'.Str::lower(Str::random(6)), 'image' => 'def.png', 'status' => 1, 'business_module' => BusinessModule::RETAIL]);

        $this->assertContains($brand->id, array_column($this->vendorGet(uri: 'api/v6/seller/brands')->json('content.data'), 'id'));
    }

    public function test_restock_brands_count_the_requests_of_each_brand(): void
    {
        $firstBrandId = $this->insertBrand(name: 'Restock brand one');
        $secondBrandId = $this->insertBrand(name: 'Restock brand two');
        $firstProductId = $this->insertSellerProduct(brandId: $firstBrandId);
        $secondProductId = $this->insertSellerProduct(brandId: $secondBrandId);
        $this->insertRestockRequests(productId: $firstProductId, count: 3);
        $this->insertRestockRequests(productId: $secondProductId, count: 1);

        $rows = collect($this->vendorGet(uri: 'api/v6/seller/restock-requests/brands')->json('content.data'))->keyBy('id');

        $this->assertSame(3, $rows[$firstBrandId]['product_count']);
        $this->assertSame(1, $rows[$secondBrandId]['product_count']);
    }

    private function expectedBrandRows(): array
    {
        app()->setLocale('en');

        return json_decode(json_encode(BrandResource::collection(app(BrandService::class)->getList(
            dataLimit: 'all',
            relations: ['translations' => fn ($query) => $query->where('locale', 'en')],
            sortBy: BrandService::SORT_OLDEST_ID,
        ))->resolve()), true);
    }

    private function vendorGet(string $uri): TestResponse
    {
        RequestMemo::flush();

        return $this->getJson($uri, [...$this->sellerHeaders(seller: $this->seller), 'lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');
    }

    private function insertBrand(string $name): int
    {
        return (int) DB::table('brands')->insertGetId([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'image' => 'def.png',
            'status' => 1,
            'business_module' => BusinessModule::RETAIL,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertSellerProduct(int $brandId): int
    {
        $product = Product::query()->where('business_module', BusinessModule::RETAIL)->orderBy('id')->firstOrFail()->replicate();
        $product->forceFill([
            'name' => 'Restock product '.Str::random(6),
            'slug' => 'restock-product-'.Str::lower(Str::random(10)),
            'added_by' => 'seller',
            'user_id' => $this->seller->id,
            'brand_id' => $brandId,
        ])->saveQuietly();

        return (int) $product->id;
    }

    private function insertRestockRequests(int $productId, int $count): void
    {
        foreach (range(1, $count) as $index) {
            DB::table('restock_products')->insert(['product_id' => $productId, 'variant' => 'v'.$index, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
