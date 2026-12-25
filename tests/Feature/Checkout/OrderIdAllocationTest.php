<?php

namespace Tests\Feature\Checkout;

use App\Enums\BusinessModule;
use App\Events\OrderPlacedEvent;
use App\Events\VendorOrderPlacingEvent;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\OrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class OrderIdAllocationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const ORDER_ID_FLOOR = 100001;

    private const ORDER_SUBTOTAL = 1000;

    private const ORDER_NOTE = 'Order id allocation characterization';

    private const IMPORTED_ORDER_DETAIL_ORDER_ID = 42;

    private const COMPETING_ORDER_GROUP_ID = 'competing-placement';

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([OrderPlacedEvent::class]);
        $this->pinSellerwiseShipping();
    }

    public function test_placed_order_ids_are_unique_above_the_floor_and_the_current_maximum(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $maxOrderIdBefore = $this->maxOrderId();

        $this->placeRetailOrder(customer: $customer);
        $this->placeRetailOrder(customer: $customer);

        $orderIds = $this->placedOrders(customer: $customer)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $this->assertCount(2, $orderIds);
        $this->assertSame($orderIds, array_values(array_unique($orderIds)));

        foreach ($orderIds as $orderId) {
            $this->assertGreaterThanOrEqual(self::ORDER_ID_FLOOR, $orderId);
            $this->assertGreaterThan($maxOrderIdBefore, $orderId);
        }
    }

    public function test_a_stale_order_detail_row_never_pulls_the_id_below_the_floor_or_the_current_maximum(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $maxOrderIdBefore = $this->maxOrderId();

        $this->replaceOrderDetailsWithImportedRow(orderId: self::IMPORTED_ORDER_DETAIL_ORDER_ID);

        $this->placeRetailOrder(customer: $customer);

        $orderId = (int) $this->placedOrders(customer: $customer)->value('id');

        $this->assertGreaterThanOrEqual(self::ORDER_ID_FLOOR, $orderId, 'The placed order took an id below the 100001 floor.');
        $this->assertGreaterThan($maxOrderIdBefore, $orderId, 'The placed order took an id at or below the current maximum order id.');
    }

    public function test_two_placements_that_read_the_same_next_id_both_succeed(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $this->requireCompetingOrderTemplate(customer: $customer);
        $maxOrderIdBefore = $this->maxOrderId();

        $preSeededOrderId = $maxOrderIdBefore + 1;
        $this->insertCompetingPlacement(orderId: $preSeededOrderId, customer: $customer);

        $midPlacementOrderId = null;

        Event::listen(VendorOrderPlacingEvent::class, function () use ($customer, &$midPlacementOrderId): void {
            if ($midPlacementOrderId !== null) {
                return;
            }

            $midPlacementOrderId = $this->maxOrderId() + 1;
            $this->insertCompetingPlacement(orderId: $midPlacementOrderId, customer: $customer);
        });

        $this->seedRetailCart(customer: $customer);
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($customer, 'customer')
                ->withSession($this->checkoutSession(customer: $customer))
                ->post(route('checkout-complete'), ['payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY]);
        } catch (QueryException $exception) {
            $this->fail('A placement racing a competing placement that took the next order id hit a database error: '.$exception->getMessage());
        }

        $this->assertNotNull($midPlacementOrderId, 'The competing placement was never inserted while the order was being placed.');
        $this->assertSame(
            [$preSeededOrderId, $midPlacementOrderId],
            DB::table('orders')->where('order_group_id', self::COMPETING_ORDER_GROUP_ID)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        );

        $placedOrders = $this->placedOrders(customer: $customer);

        $this->assertCount(1, $placedOrders);

        $placedOrderId = (int) $placedOrders->first()->id;

        $this->assertNotContains($placedOrderId, [$preSeededOrderId, $midPlacementOrderId]);
        $this->assertGreaterThanOrEqual(self::ORDER_ID_FLOOR, $placedOrderId);
        $this->assertGreaterThan($preSeededOrderId, $placedOrderId);
    }

    public function test_the_first_placed_order_takes_the_floor_id(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        DB::table('orders')->where('id', '>=', self::ORDER_ID_FLOOR)->delete();

        $this->placeRetailOrder(customer: $customer);

        $this->assertSame(self::ORDER_ID_FLOOR, (int) $this->placedOrders(customer: $customer)->value('id'));
    }

    public function test_a_concurrent_first_order_that_took_the_floor_id_makes_placement_retry_with_the_next_id(): void
    {
        $this->requireCashOnDelivery();
        $customer = $this->customer();
        $this->requireCompetingOrderTemplate(customer: $customer);
        $template = (array) DB::table('orders')->where('customer_id', '!=', $customer->id)->orderBy('id')->first();
        DB::table('orders')->where('id', '>=', self::ORDER_ID_FLOOR)->delete();

        $hasCompetitorInserted = false;
        DB::connection()->beforeExecuting(function (string $query) use ($template, &$hasCompetitorInserted): void {
            if ($hasCompetitorInserted || ! str_starts_with($query, 'insert into `orders`')) {
                return;
            }
            $hasCompetitorInserted = true;
            DB::table('orders')->insert([...$template, 'id' => self::ORDER_ID_FLOOR, 'order_group_id' => self::COMPETING_ORDER_GROUP_ID]);
        });

        $this->placeRetailOrder(customer: $customer);

        $placedOrderId = (int) $this->placedOrders(customer: $customer)->value('id');
        $this->assertTrue($hasCompetitorInserted);
        $this->assertSame(self::COMPETING_ORDER_GROUP_ID, DB::table('orders')->where('id', self::ORDER_ID_FLOOR)->value('order_group_id'));
        $this->assertGreaterThan(self::ORDER_ID_FLOOR, $placedOrderId);
    }

    private function requireCompetingOrderTemplate(User $customer): void
    {
        $hasOrderTemplate = DB::table('orders')->where('customer_id', '!=', $customer->id)->exists();

        if (! $hasOrderTemplate || ! DB::table('order_details')->exists()) {
            $this->markTestSkipped('Test database has no order and order detail rows to copy for a competing placement.');
        }
    }

    private function insertCompetingPlacement(int $orderId, User $customer): void
    {
        $order = (array) DB::table('orders')->where('customer_id', '!=', $customer->id)->orderBy('id')->first();
        $orderDetail = (array) DB::table('order_details')->orderBy('id')->first();

        DB::table('orders')->insert([...$order, 'id' => $orderId, 'order_group_id' => self::COMPETING_ORDER_GROUP_ID]);
        DB::table('order_details')->insert([...array_diff_key($orderDetail, ['id' => true]), 'order_id' => $orderId]);
    }

    private function replaceOrderDetailsWithImportedRow(int $orderId): void
    {
        $orderDetail = (array) DB::table('order_details')->orderBy('id')->first();

        if ($orderDetail === []) {
            $this->markTestSkipped('Test database has no order detail row to copy.');
        }

        DB::table('order_details')->delete();
        DB::table('order_details')->insert([...array_diff_key($orderDetail, ['id' => true]), 'order_id' => $orderId]);
    }

    private function placeRetailOrder(User $customer): void
    {
        $this->seedRetailCart(customer: $customer);

        $this->actingAs($customer, 'customer')
            ->withSession($this->checkoutSession(customer: $customer))
            ->post(route('checkout-complete'), ['payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY])
            ->assertRedirect(route('account-oder'));
    }

    private function maxOrderId(): int
    {
        return (int) DB::table('orders')->max('id');
    }

    private function placedOrders(User $customer): Collection
    {
        return Order::query()
            ->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL, 'order_note' => self::ORDER_NOTE])
            ->where('created_at', '>=', now()->subMinutes(5))
            ->orderBy('id')
            ->get();
    }

    private function seedRetailCart(User $customer): void
    {
        $product = $this->retailProduct();

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.add'), ['id' => $product->id, 'quantity' => $this->orderQuantity(product: $product)])
            ->assertOk();

        $cartGroupId = Cart::query()
            ->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL])
            ->value('cart_group_id');

        if ($cartGroupId === null) {
            $this->markTestSkipped('The retail product could not be added to the cart on this fixture.');
        }

        $this->selectShippingMethod(customer: $customer, product: $product, cartGroupId: (string) $cartGroupId);
    }

    private function selectShippingMethod(User $customer, Model $product, string $cartGroupId): void
    {
        $isOrderWise = ShippingType::query()
            ->where(['seller_id' => (int) $product->user_id, 'context' => BusinessModule::RETAIL])
            ->value('shipping_type') === 'order_wise';

        if (! $isOrderWise) {
            return;
        }

        $method = ShippingMethod::query()
            ->where(['creator_id' => (int) $product->user_id, 'creator_type' => 'seller', 'status' => 1, 'context' => BusinessModule::RETAIL])
            ->first();

        if ($method === null) {
            $this->markTestSkipped('The retail seller has no active order-wise shipping method on this fixture.');
        }

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $method->id]))
            ->assertOk();
    }

    /** @return array<string, mixed> */
    private function checkoutSession(User $customer): array
    {
        $address = $this->addressFor(customer: $customer);

        return [
            'address_id' => $address->id,
            'billing_address_id' => $address->id,
            'order_note' => self::ORDER_NOTE,
        ];
    }

    private function addressFor(User $customer): ShippingAddress
    {
        if (getWebConfig(name: 'delivery_country_restriction') || getWebConfig(name: 'delivery_zip_code_area_restriction')) {
            $this->markTestSkipped('Test database restricts delivery areas.');
        }

        return ShippingAddress::query()->firstOrCreate(
            ['customer_id' => $customer->id, 'is_guest' => 0, 'contact_person_name' => 'Order id allocation fixture'],
            [
                'address_type' => 'home',
                'address' => 'Allocation road 1',
                'city' => 'Dhaka',
                'zip' => '1200',
                'country' => 'Bangladesh',
                'phone' => '01700000000',
                'latitude' => '23.8',
                'longitude' => '90.4',
                'is_billing' => 0,
            ],
        );
    }

    private function customer(): User
    {
        $customer = User::query()->where('id', '>', 0)->where('is_active', 1)->first();

        if ($customer === null) {
            $this->markTestSkipped('Test database has no active customer.');
        }

        Cart::query()->where('customer_id', $customer->id)->delete();

        if (blank($customer->phone)) {
            $customer->forceFill(['phone' => '01700000000'])->save();
        }

        return $customer;
    }

    private function retailProduct(): Model
    {
        $product = Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->active()
            ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
            ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->whereColumn('current_stock', '>=', 'minimum_order_qty')
            ->where('minimum_order_qty', '>', 0)
            ->where('unit_price', '>', 0)
            ->whereRaw('current_stock * unit_price >= ?', [self::ORDER_SUBTOTAL * 3])
            ->orderBy('id')
            ->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no active retail physical product without variations.');
        }

        return $product;
    }

    private function orderQuantity(Model $product): int
    {
        return max((int) $product->minimum_order_qty, (int) ceil(self::ORDER_SUBTOTAL / (float) $product->unit_price));
    }

    private function requireCashOnDelivery(): void
    {
        $setting = getWebConfig(name: 'cash_on_delivery');

        if (! (is_array($setting) ? (int) ($setting['status'] ?? 0) === 1 : (bool) $setting)) {
            $this->markTestSkipped('Test database has cash_on_delivery turned off.');
        }
    }
}
