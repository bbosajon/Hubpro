<?php

namespace Tests\Feature\Product;

use App\Models\Admin;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class MultipleProductDetailsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_no_selected_product_renders_no_product_instead_of_the_whole_catalogue(): void
    {
        $this->requireFixture(Product::query()->where('business_module', 'retail')->first(), 'retail product');

        $response = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.products.multiple-product-details'))
            ->assertOk();

        $this->assertStringNotContainsString('select-product-item', $response->json('result'));
    }

    public function test_only_the_selected_products_are_rendered_with_one_query_for_their_vendor_shops(): void
    {
        $productIds = Product::query()->where('business_module', 'retail')->orderBy('id')->limit(3)->pluck('id')->all();
        $this->requireFixture($productIds === [] ? null : $productIds, 'retail products');

        DB::enableQueryLog();
        $response = $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.retail.products.multiple-product-details', ['productIds' => $productIds]))
            ->assertOk();
        $sellerShopQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from `shops` where `shops`.`seller_id`'));

        $this->assertSame(count($productIds), substr_count($response->json('result'), 'select-product-item'));
        $this->assertLessThanOrEqual(1, $sellerShopQueries->count());
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}
