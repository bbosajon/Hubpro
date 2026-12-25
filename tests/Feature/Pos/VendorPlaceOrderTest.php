<?php

namespace Tests\Feature\Pos;

use App\Enums\SessionKey;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorPlaceOrderTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR = 1;

    private const OTHER_VENDOR = 2;

    private const VENDOR_PRODUCT = 6;

    private const ADMIN_PRODUCT = 1;

    private const STARTING_STOCK = 50;

    private int $otherVendorProduct;

    private const WALK_IN_CART = 'walk-in-customer-vendorplace1';

    private const POS_SETTING = 'seller_pos';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        DB::table('products')->whereIn('id', [self::VENDOR_PRODUCT, self::ADMIN_PRODUCT])->update(['current_stock' => self::STARTING_STOCK]);
        $this->otherVendorProduct = $this->insertOtherVendorProduct();
        DB::table('sellers')->whereIn('id', [self::VENDOR, self::OTHER_VENDOR])->update(['pos_status' => 1]);
        $this->setBusinessPos(isEnabled: true);

        $this->actingAs(Seller::query()->findOrFail(self::VENDOR), 'seller');
        $this->withSession([
            'local' => 'en',
            SessionKey::CURRENT_USER => self::WALK_IN_CART,
            SessionKey::CART_NAME => [self::WALK_IN_CART],
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_tampered_amount_is_rejected_and_nothing_is_written(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 3));
        $cartBefore = $this->cart();
        $ordersBefore = $this->orderCount();

        $response = $this->placeOrder(amount: $payable - 5);

        $response->assertOk()->assertJsonPath('status', 'error');
        $this->assertStringContainsString('The cart changed', $response->json('message'));
        $this->assertStringContainsString('name="amount"', (string) $response->json('view'));
        $this->assertEmpty(session('laravel-toaster-magic::messages'));
        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(50, $this->stock(self::VENDOR_PRODUCT));
        $this->assertEquals($cartBefore, $this->cart());
        $this->assertSame(self::WALK_IN_CART, session(SessionKey::CURRENT_USER));
    }

    public function test_a_wallet_payment_is_refused_before_any_debit_or_vendor_earning(): void
    {
        $this->setWalletStatus(isEnabled: true);
        $customerCart = 'saved-customer-2';
        DB::table('users')->where('id', 2)->update(['wallet_balance' => 100000]);
        session()->put(SessionKey::CURRENT_USER, $customerCart);
        session()->put(SessionKey::CART_NAME, [$customerCart]);
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1));
        $earningBefore = $this->vendorTotalEarning();
        $ordersBefore = $this->orderCount();

        $response = $this->postJson(route('vendor.retail.pos.order-place'), ['type' => 'wallet', 'amount' => $payable]);

        $response->assertUnprocessable()->assertJsonPath('errors.0.error_code', 'type');
        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertEqualsWithDelta(100000, (float) DB::table('users')->where('id', 2)->value('wallet_balance'), 0.001);
        $this->assertEqualsWithDelta($earningBefore, $this->vendorTotalEarning(), 0.001);
    }

    public function test_the_order_is_placed_with_the_server_computed_total(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 3));
        $ordersBefore = $this->orderCount();

        $this->placeOrder(amount: $payable)->assertOk()->assertJsonMissingPath('status');

        $this->assertSame($ordersBefore + 1, $this->orderCount());
        $order = DB::table('orders')->where('id', session('last_order'))->first();
        $this->assertNotNull($order);
        $this->assertSame(self::VENDOR, (int) $order->seller_id);
        $this->assertSame('seller', $order->seller_is);
        $this->assertEqualsWithDelta(currencyConverter(amount: $payable), (float) $order->order_amount, 0.01);
        $this->assertSame(47, $this->stock(self::VENDOR_PRODUCT));
        $this->assertNull(session(self::WALK_IN_CART));
    }

    public function test_the_order_takes_its_id_from_its_own_insert_without_a_reserved_blank_row(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1));
        $orderWrites = [];
        DB::listen(function ($query) use (&$orderWrites): void {
            if (preg_match('/^(insert into|delete from) `orders`/i', $query->sql)) {
                $orderWrites[] = $query->sql;
            }
        });

        $this->placeOrder(amount: $payable)->assertOk()->assertJsonMissingPath('status');

        $this->assertCount(1, $orderWrites);
        $this->assertStringStartsWith('insert into', $orderWrites[0]);
        $this->assertSame((int) DB::table('orders')->max('id'), (int) session('last_order'));
    }

    public function test_the_order_tax_rows_are_saved_for_the_vendor(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 3));

        $this->placeOrder(amount: $payable)->assertOk();

        $rows = DB::table('order_taxes')->where('order_id', session('last_order'))->get();

        if ($rows->isEmpty()) {
            $this->markTestSkipped('Test database charges no tax on this POS order.');
        }

        $this->assertSame(['seller'], $rows->pluck('seller_type')->unique()->values()->all());
        $this->assertSame([self::VENDOR], $rows->pluck('seller_id')->map(fn (mixed $sellerId): int => (int) $sellerId)->unique()->values()->all());
    }

    public function test_a_smuggled_line_of_another_vendor_is_neither_charged_nor_ordered(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 2));
        $cart = $this->cart();
        $ownLine = array_values(array_filter($cart, 'is_array'))[0];
        session()->put(self::WALK_IN_CART, [$ownLine, [...$ownLine, 'id' => $this->otherVendorProduct, 'price' => 50.0, 'quantity' => 4], 'add_to_cart_time' => $cart['add_to_cart_time'] ?? now()]);
        $ordersBefore = $this->orderCount();

        $this->placeOrder(amount: $payable + 200)->assertOk()->assertJsonPath('status', 'error');
        $this->assertSame($ordersBefore, $this->orderCount());

        $this->placeOrder(amount: $payable)->assertOk()->assertJsonMissingPath('status');

        $orderId = session('last_order');
        $this->assertSame([self::VENDOR_PRODUCT], DB::table('order_details')->where('order_id', $orderId)->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(50, $this->stock($this->otherVendorProduct));
    }

    public function test_placing_an_order_is_refused_when_the_vendor_pos_is_off(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1));
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 0]);
        $cartBefore = $this->cart();
        $ordersBefore = $this->orderCount();

        $response = $this->placeOrder(amount: $payable);

        $response->assertOk()->assertJsonPath('status', 'error')->assertJsonPath('message', translate('Access denied!!'));
        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(50, $this->stock(self::VENDOR_PRODUCT));
        $this->assertEquals($cartBefore, $this->cart());
    }

    public function test_placing_an_order_is_refused_when_the_business_turned_vendor_pos_off(): void
    {
        $payable = $this->payableAmount($this->addToCart(productId: self::VENDOR_PRODUCT, quantity: 1));
        $this->setBusinessPos(isEnabled: false);
        $ordersBefore = $this->orderCount();

        $this->placeOrder(amount: $payable)->assertOk()->assertJsonPath('status', 'error');

        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(50, $this->stock(self::VENDOR_PRODUCT));
    }

    public function test_the_pos_screen_redirects_when_the_vendor_pos_is_off(): void
    {
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 0]);

        $this->get(route('vendor.retail.pos.index'))->assertRedirect(route('vendor.retail.dashboard.index'));
    }

    public function test_another_vendors_product_cannot_be_added_to_the_cart(): void
    {
        $response = $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => $this->otherVendorProduct, 'quantity' => 1]);

        $response->assertOk()->assertJsonPath('data', 'custom-error');
        $this->assertSame([], array_values(array_filter($this->cart(), 'is_array')));
    }

    public function test_an_admin_product_cannot_be_added_to_the_cart(): void
    {
        $response = $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => self::ADMIN_PRODUCT, 'quantity' => 1]);

        $response->assertOk()->assertJsonPath('data', 'custom-error');
        $this->assertSame([], array_values(array_filter($this->cart(), 'is_array')));
    }

    public function test_another_vendors_product_price_cannot_be_read(): void
    {
        $this->post(route('vendor.retail.pos.get-variant-price'), ['id' => $this->otherVendorProduct, 'quantity' => 1])->assertNotFound();
    }

    public function test_another_vendors_order_details_are_not_shown(): void
    {
        $otherOrderId = DB::table('orders')->where('seller_is', 'seller')->where('seller_id', self::OTHER_VENDOR)->value('id');
        $this->requireFixture($otherOrderId, 'an order of another vendor');

        $this->post(route('vendor.retail.pos.order-details', ['id' => $otherOrderId]))->assertNotFound();
    }

    public function test_the_api_refuses_a_pos_order_when_the_vendor_pos_is_off(): void
    {
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 0, 'auth_token' => Str::random(50)]);
        $seller = Seller::query()->findOrFail(self::VENDOR);
        $ordersBefore = $this->orderCount();

        $response = $this->postJson('api/v6/seller/pos/orders', [
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 60,
            'modified_cart' => [['id' => self::VENDOR_PRODUCT, 'quantity' => 1, 'price' => 60, 'discounted_price' => 60, 'discount' => 0, 'applied_tax_amount' => 0]],
        ], $this->sellerHeaders($seller));

        $response->assertForbidden()->assertJsonPath('identical_code', 'pos_order_access_denied_403');
        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(50, $this->stock(self::VENDOR_PRODUCT));
    }

    public function test_cart_quick_view_and_customer_search_are_refused_when_the_vendor_pos_is_off(): void
    {
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 0]);

        $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => self::VENDOR_PRODUCT, 'quantity' => 1])
            ->assertOk()->assertJsonPath('status', 'error')->assertJsonPath('message', translate('Access denied!!'));
        $this->assertSame([], array_values(array_filter($this->cart(), 'is_array')));

        $this->getJson(route('vendor.retail.pos.quick-view', ['product_id' => self::VENDOR_PRODUCT]))
            ->assertOk()->assertJsonPath('status', 'error');
        $this->getJson(route('vendor.retail.pos.customer-search', ['searchValue' => 'a']))
            ->assertOk()->assertJsonPath('status', 'error');
        $this->post(route('vendor.retail.pos.quantity-update'), ['key' => self::VENDOR_PRODUCT, 'quantity' => 2])
            ->assertOk()->assertJsonPath('status', 'error');
    }

    public function test_the_api_refuses_every_pos_route_when_the_vendor_pos_is_off(): void
    {
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 0, 'auth_token' => Str::random(50)]);
        $headers = $this->sellerHeaders(Seller::query()->findOrFail(self::VENDOR));

        foreach (['categories', 'products', 'products/barcode?code=1', 'customers'] as $uri) {
            $this->getJson('api/v6/seller/pos/'.$uri, $headers)->assertForbidden()->assertJsonPath('identical_code', 'pos_access_denied_403');
        }

        $this->postJson('api/v6/seller/pos/tax-amount', ['cart' => [['id' => self::VENDOR_PRODUCT, 'quantity' => 1]]], $headers)
            ->assertForbidden()->assertJsonPath('identical_code', 'pos_access_denied_403');
        $this->postJson('api/v6/seller/pos/customers', [], $headers)
            ->assertForbidden()->assertJsonPath('identical_code', 'pos_access_denied_403');
        $this->getJson('api/v6/seller/pos/orders/1/invoice', $headers)
            ->assertForbidden()->assertJsonPath('identical_code', 'pos_invoice_access_denied_403');
    }

    public function test_the_api_still_serves_pos_routes_when_the_vendor_pos_is_on(): void
    {
        DB::table('sellers')->where('id', self::VENDOR)->update(['auth_token' => Str::random(50)]);
        $headers = $this->sellerHeaders(Seller::query()->findOrFail(self::VENDOR));

        $this->getJson('api/v6/seller/pos/categories', $headers)->assertOk()->assertJsonPath('identical_code', 'data_fetched_200');
        $this->getJson('api/v6/seller/pos/customers', $headers)->assertOk()->assertJsonPath('identical_code', 'data_fetched_200');
    }

    public function test_the_vendor_order_place_route_is_locked_against_concurrent_requests(): void
    {
        $route = app('router')->getRoutes()->getByName('vendor.retail.pos.order-place');

        $this->assertNotNull($route);
        $this->assertSame(30, $route->locksFor());
    }

    private function insertOtherVendorProduct(): int
    {
        $product = (array) DB::table('products')->where('id', self::VENDOR_PRODUCT)->first();
        unset($product['id']);

        return (int) DB::table('products')->insertGetId([
            ...$product,
            'user_id' => self::OTHER_VENDOR,
            'added_by' => 'seller',
            'slug' => 'other-vendor-'.Str::lower(Str::random(10)),
            'current_stock' => self::STARTING_STOCK,
        ]);
    }

    private function setBusinessPos(bool $isEnabled): void
    {
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => self::POS_SETTING], data: ['value' => $isEnabled ? 1 : 0]);
    }

    private function setWalletStatus(bool $isEnabled): void
    {
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => BusinessSettingService::WALLET_STATUS], data: ['value' => $isEnabled ? 1 : 0]);
    }

    private function vendorTotalEarning(): float
    {
        return (float) DB::table('seller_wallets')->where('seller_id', self::VENDOR)->value('total_earning');
    }

    private function addToCart(int $productId, int $quantity): TestResponse
    {
        return $this->post(route('vendor.retail.pos.add-to-cart'), ['id' => $productId, 'quantity' => $quantity])->assertOk();
    }

    private function placeOrder(float $amount): TestResponse
    {
        return $this->post(route('vendor.retail.pos.order-place'), [
            'type' => 'cash',
            'amount' => $amount,
            'paid_amount' => $amount,
        ]);
    }

    private function cart(): array
    {
        return session(self::WALK_IN_CART) ?? [];
    }

    private function orderCount(): int
    {
        return DB::table('orders')->count();
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('current_stock');
    }

    private function payableAmount(TestResponse $response): float
    {
        preg_match('/name="amount"[^>]*value="([^"]*)"/', (string) $response->json('view'), $matches);

        return (float) ($matches[1] ?? -1);
    }
}
