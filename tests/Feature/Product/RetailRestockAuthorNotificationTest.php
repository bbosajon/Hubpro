<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Events\RequestProductRestockEvent;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Product;
use App\Models\Seller;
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

class RetailRestockAuthorNotificationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const VENDOR_DEVICE_TOKEN = 'vendor-device-token';

    private const API_URI = 'api/v6/customer/restock-requests';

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

    public function test_an_app_restock_request_on_a_vendor_product_notifies_that_vendors_device(): void
    {
        $product = $this->createProduct(seller: $this->vendorWithDeviceToken(token: self::VENDOR_DEVICE_TOKEN));

        $this->actingAs($this->createCustomer(), 'api')
            ->postJson(self::API_URI, ['id' => $product->id])
            ->assertJsonPath('identical_code', config('response.restock_request_sent.identical_code'));

        Event::assertDispatchedTimes(RequestProductRestockEvent::class, 1);
        Event::assertDispatched(RequestProductRestockEvent::class, fn (RequestProductRestockEvent $event): bool => $event->data['firebase_token'] === self::VENDOR_DEVICE_TOKEN
            && $event->data['business_module'] === BusinessModule::RETAIL);
    }

    public function test_a_storefront_restock_request_on_a_vendor_product_notifies_that_vendors_device(): void
    {
        $product = $this->createProduct(seller: $this->vendorWithDeviceToken(token: self::VENDOR_DEVICE_TOKEN));

        $this->actingAs($this->createCustomer(), 'customer')
            ->postJson(route('cart.product-restock-request'), ['id' => $product->id, 'product_variation_code' => ''])
            ->assertOk();

        Event::assertDispatched(RequestProductRestockEvent::class, fn (RequestProductRestockEvent $event): bool => $event->data['firebase_token'] === self::VENDOR_DEVICE_TOKEN);
    }

    public function test_an_in_house_product_or_a_vendor_without_a_device_sends_nothing(): void
    {
        $customer = $this->createCustomer();

        $this->actingAs($customer, 'api')->postJson(self::API_URI, ['id' => $this->createProduct(seller: null)->id])->assertOk();
        $this->actingAs($customer, 'api')->postJson(self::API_URI, ['id' => $this->createProduct(seller: $this->vendorWithDeviceToken(token: null))->id])->assertOk();

        Event::assertNotDispatched(RequestProductRestockEvent::class);
    }

    public function test_a_repeated_request_is_refused_and_notifies_only_once(): void
    {
        $product = $this->createProduct(seller: $this->vendorWithDeviceToken(token: self::VENDOR_DEVICE_TOKEN));
        $customer = $this->createCustomer();

        $this->actingAs($customer, 'api')->postJson(self::API_URI, ['id' => $product->id]);
        $this->actingAs($customer, 'api')
            ->postJson(self::API_URI, ['id' => $product->id])
            ->assertJsonPath('identical_code', config('response.restock_request_already_sent.identical_code'));

        Event::assertDispatchedTimes(RequestProductRestockEvent::class, 1);
    }

    private function vendorWithDeviceToken(?string $token): Seller
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved vendor',
        );
        DB::table('sellers')->where('id', $seller->id)->update(['cm_firebase_token' => $token]);

        return $seller->fresh();
    }

    private function createProduct(?Seller $seller): Product
    {
        $template = $this->requireFixture(
            Product::query()->withoutGlobalScopes()->where('business_module', BusinessModule::RETAIL)->where('status', 1)->orderBy('id')->first(),
            'active retail product',
        );
        $product = $template->replicate();
        $product->forceFill([
            'added_by' => $seller === null ? ProductService::ADDED_BY_ADMIN : ProductService::ADDED_BY_SELLER,
            'user_id' => $seller?->id ?? self::IN_HOUSE_SELLER_ID,
            'slug' => 'restock-author-'.Str::lower(Str::random(12)),
            'code' => 'RA'.random_int(100000, 999999),
            'current_stock' => 0,
            'choice_options' => json_encode([]),
            'colors' => json_encode([]),
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
        ])->save();

        return $product;
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Restock Customer',
            'f_name' => 'Restock',
            'l_name' => 'Customer',
            'email' => 'restock-customer-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1700950'.random_int(1000, 9999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
