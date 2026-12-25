<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Events\RequestProductRestockEvent;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WebRestockRequestTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const API_URI = 'api/v6/customer/restock-requests';

    private const CHOICE_NAME = 'choice_1';

    private const CHOICE_VALUE = 'X L';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        Passport::$validateKeyPermissions = false;
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        Event::fake([RequestProductRestockEvent::class]);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_a_guest_storefront_request_is_refused_and_writes_no_customer_less_row(): void
    {
        $color = $this->color();
        $product = $this->createProduct(colorCode: $color->code);

        $this->withSession(['local' => 'en'])
            ->postJson(route('cart.product-restock-request'), $this->variantPayload(product: $product, colorCode: $color->code))
            ->assertOk()
            ->assertJson(['status' => 'error', 'message' => 'Please sign in to request a restock']);

        $this->assertFalse(DB::table('restock_products')->where('product_id', $product->id)->exists());
        $this->assertFalse(DB::table('restock_product_customers')->whereNull('customer_id')->where('created_at', '>=', now()->subMinute())->exists());
    }

    public function test_the_storefront_and_the_app_share_one_row_for_the_same_variant(): void
    {
        $color = $this->color();
        $product = $this->createProduct(colorCode: $color->code);
        $customer = $this->createCustomer();

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.product-restock-request'), $this->variantPayload(product: $product, colorCode: $color->code) + ['product_variation_code' => 'stale-hidden-code'])
            ->assertOk()
            ->assertJson(['status' => 'success']);

        $this->actingAs($customer, 'api')
            ->postJson(self::API_URI, $this->variantPayload(product: $product, colorCode: $color->code))
            ->assertJsonPath('identical_code', config('response.restock_request_already_sent.identical_code'));

        $this->assertSame(
            [$color->name.'-'.str_replace(' ', '', self::CHOICE_VALUE)],
            DB::table('restock_products')->where('product_id', $product->id)->pluck('variant')->all(),
        );
    }

    public function test_a_product_without_variants_is_stored_with_the_same_empty_variant_as_the_app(): void
    {
        $product = $this->createProduct(colorCode: null);
        $customer = $this->createCustomer();

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.product-restock-request'), ['id' => $product->id, 'product_variation_code' => ''])
            ->assertJson(['status' => 'success']);

        $this->actingAs($customer, 'api')
            ->postJson(self::API_URI, ['id' => $product->id])
            ->assertJsonPath('identical_code', config('response.restock_request_already_sent.identical_code'));

        $this->assertSame(1, DB::table('restock_products')->where('product_id', $product->id)->count());
    }

    public function test_an_array_choice_value_is_refused_without_a_row(): void
    {
        $color = $this->color();
        $product = $this->createProduct(colorCode: $color->code);

        $this->actingAs($this->createCustomer(), 'customer')
            ->postJson(route('cart.product-restock-request'), [...$this->variantPayload(product: $product, colorCode: $color->code), self::CHOICE_NAME => [self::CHOICE_VALUE]])
            ->assertStatus(422);

        $this->assertFalse(DB::table('restock_products')->where('product_id', $product->id)->exists());
    }

    private function variantPayload(Product $product, string $colorCode): array
    {
        return ['id' => $product->id, 'color' => $colorCode, self::CHOICE_NAME => self::CHOICE_VALUE];
    }

    private function color(): object
    {
        return $this->requireFixture(DB::table('colors')->whereNotNull('code')->orderBy('id')->first(), 'color');
    }

    private function createProduct(?string $colorCode): Product
    {
        $template = $this->requireFixture(
            Product::query()->withoutGlobalScopes()->where('business_module', BusinessModule::RETAIL)->where('status', 1)->orderBy('id')->first(),
            'active retail product',
        );
        $product = $template->replicate();
        $product->forceFill([
            'added_by' => ProductService::ADDED_BY_ADMIN,
            'user_id' => self::IN_HOUSE_SELLER_ID,
            'slug' => 'web-restock-'.Str::lower(Str::random(12)),
            'code' => 'WR'.random_int(100000, 999999),
            'current_stock' => 0,
            'choice_options' => json_encode($colorCode === null ? [] : [['name' => self::CHOICE_NAME, 'title' => 'Size', 'options' => [self::CHOICE_VALUE]]]),
            'colors' => json_encode($colorCode === null ? [] : [$colorCode]),
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
        ])->save();

        return $product;
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Web Restock',
            'f_name' => 'Web',
            'l_name' => 'Restock',
            'email' => 'web-restock-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1700951'.random_int(1000, 9999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
