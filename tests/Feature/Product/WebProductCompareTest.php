<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Models\User;
use App\Services\New\ProductService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WebProductCompareTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const AJAX_HEADERS = ['X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    public function test_a_guest_compare_tab_post_is_refused_and_writes_no_customer_less_row(): void
    {
        $product = $this->createProduct(status: 1);

        $this->withSession(['local' => 'en'])
            ->from('/products')
            ->post(route('product-compare.store'), ['product_id' => $product->id])
            ->assertRedirect('/products');

        $this->assertFalse(DB::table('product_compares')->where('product_id', $product->id)->exists());
    }

    public function test_a_guest_ajax_add_is_refused_and_writes_nothing(): void
    {
        $product = $this->createProduct(status: 1);

        $this->withSession(['local' => 'en'])
            ->withHeaders(self::AJAX_HEADERS)
            ->post(route('product-compare.store'), ['product_id' => $product->id])
            ->assertOk()
            ->assertJson(['value' => 0, 'error' => 'Please login your account']);

        $this->assertFalse(DB::table('product_compares')->where('product_id', $product->id)->exists());
    }

    public function test_an_inactive_product_is_refused_on_ajax_and_compare_tab_adds(): void
    {
        $product = $this->createProduct(status: 0);
        $customer = $this->createCustomer();

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->withHeaders(self::AJAX_HEADERS)
            ->post(route('product-compare.store'), ['product_id' => $product->id])
            ->assertOk()
            ->assertJson(['value' => 3, 'error' => 'Product not found']);

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->withHeaders(['X-Requested-With' => ''])
            ->from('/product-compare')
            ->post(route('product-compare.store'), ['product_id' => $product->id])
            ->assertRedirect('/product-compare');

        $this->assertFalse(DB::table('product_compares')->where('product_id', $product->id)->exists());
    }

    public function test_an_active_product_is_added_to_the_signed_in_customer_list(): void
    {
        $product = $this->createProduct(status: 1);
        $customer = $this->createCustomer();

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->withHeaders(self::AJAX_HEADERS)
            ->post(route('product-compare.store'), ['product_id' => $product->id])
            ->assertOk()
            ->assertJson(['value' => 1, 'compare_product_ids' => [$product->id]]);

        $this->assertSame(
            [$customer->id],
            DB::table('product_compares')->where('product_id', $product->id)->pluck('user_id')->map(fn ($userId): int => (int) $userId)->all(),
        );
    }

    private function createProduct(int $status): Product
    {
        $template = $this->requireFixture(
            Product::query()->withoutGlobalScopes()->where('business_module', BusinessModule::RETAIL)->where('status', 1)->orderBy('id')->first(),
            'active retail product',
        );
        $product = $template->replicate();
        $product->forceFill([
            'added_by' => ProductService::ADDED_BY_ADMIN,
            'user_id' => self::IN_HOUSE_SELLER_ID,
            'slug' => 'web-compare-'.Str::lower(Str::random(12)),
            'code' => 'WC'.random_int(100000, 999999),
            'status' => $status,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
        ])->save();

        return $product;
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Web Compare',
            'f_name' => 'Web',
            'l_name' => 'Compare',
            'email' => 'web-compare-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1700952'.random_int(1000, 9999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
