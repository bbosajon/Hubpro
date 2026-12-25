<?php

namespace Tests\Feature\Cart;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\OrderEditService;
use App\Services\New\ShippingTypeService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class FreeDeliveryThresholdTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const SUBTOTAL = 3272.0;

    private const SHIPPING_COST = 40.0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_an_in_house_cart_below_the_order_settings_amount_pays_shipping_when_admin_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', orderSettingsAmount: 5000, inHouseAmount: 1);
        $row = $this->addInHouseRow();

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertEqualsWithDelta(5000.0 - self::SUBTOTAL, (float) $freeDelivery['amount_need'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_an_in_house_cart_over_the_order_settings_amount_gets_free_delivery_even_with_its_setup_off(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', orderSettingsAmount: 1000, inHouseAmount: 9000, isInHouseActive: false);
        $row = $this->addInHouseRow();

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(1000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertGreaterThan(0, (float) $freeDelivery['shipping_cost_saved']);
        $this->assertEqualsWithDelta(
            (float) $this->cartService()->getShippingCost(cartGroupId: (string) $row->cart_group_id, type: CartService::TYPE_CHECKED),
            (float) $freeDelivery['shipping_cost_saved'],
            0.0001,
        );
    }

    public function test_an_in_house_cart_reads_the_in_house_setup_when_each_shop_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'seller', orderSettingsAmount: 1, inHouseAmount: 5000);
        $row = $this->addInHouseRow();

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_an_in_house_cart_gets_no_free_delivery_when_its_setup_is_off_and_each_shop_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'seller', orderSettingsAmount: 1, inHouseAmount: 1, isInHouseActive: false);
        $row = $this->addInHouseRow();

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(0, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_no_shop_gets_free_delivery_while_the_global_switch_is_off(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', orderSettingsAmount: 1, inHouseAmount: 1);
        $this->pinBusinessSetting(type: 'free_delivery_status', value: 0);
        RequestMemo::flush();
        $row = $this->addInHouseRow();

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(0, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_a_vendor_reads_the_order_settings_amount_when_admin_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', orderSettingsAmount: 5000, inHouseAmount: 1);
        $seller = $this->seller();
        $seller->forceFill(['free_delivery_status' => 1, 'free_delivery_over_amount' => 1])->save();

        $threshold = $this->cartService()->getFreeDeliveryThreshold(isInHouse: false, seller: $seller->fresh());

        $this->assertSame(['status' => 1, 'amount' => 5000.0], $threshold);
    }

    public function test_a_vendor_reads_its_own_amount_when_each_shop_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'seller', orderSettingsAmount: 1, inHouseAmount: 1);
        $seller = $this->seller();
        $seller->forceFill(['free_delivery_status' => 1, 'free_delivery_over_amount' => 750])->save();

        $this->assertSame(['status' => 1, 'amount' => 750.0], $this->cartService()->getFreeDeliveryThreshold(isInHouse: false, seller: $seller->fresh()));

        $seller->forceFill(['free_delivery_status' => 0])->save();

        $this->assertSame(0, $this->cartService()->getFreeDeliveryThreshold(isInHouse: false, seller: $seller->fresh())['status']);
    }

    public function test_editing_an_in_house_order_follows_the_same_threshold(): void
    {
        $editedProducts = [['price' => self::SUBTOTAL, 'discount' => 0, 'qty' => 1]];

        $this->pinFreeDelivery(responsibility: 'admin', orderSettingsAmount: 5000, inHouseAmount: 1);
        $adminResponsible = $this->orderEditService()->calculateEditFreeDelivery(
            order: ['seller_is' => 'admin'],
            editedProducts: $editedProducts,
            shippingCost: self::SHIPPING_COST,
            seller: null,
            inHouseFreeDeliveryStatus: 1,
        );

        $this->assertSame(1, (int) $adminResponsible['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $adminResponsible['amount'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $adminResponsible['shipping_cost_saved'], 0.0001);

        $this->pinFreeDelivery(responsibility: 'seller', orderSettingsAmount: 5000, inHouseAmount: 1);
        $shopResponsible = $this->orderEditService()->calculateEditFreeDelivery(
            order: ['seller_is' => 'admin'],
            editedProducts: $editedProducts,
            shippingCost: self::SHIPPING_COST,
            seller: null,
            inHouseFreeDeliveryStatus: 1,
        );

        $this->assertEqualsWithDelta(1.0, (float) $shopResponsible['amount'], 0.0001);
        $this->assertEqualsWithDelta(self::SHIPPING_COST, (float) $shopResponsible['shipping_cost_saved'], 0.0001);
    }

    private function pinFreeDelivery(string $responsibility, float $orderSettingsAmount, float $inHouseAmount, bool $isInHouseActive = true): void
    {
        $this->pinBusinessSettings(settings: [
            'free_delivery_status' => 1,
            'free_delivery_responsibility' => $responsibility,
            'free_delivery_over_amount_seller' => $orderSettingsAmount,
            'inhouse_free_delivery_status' => $isInHouseActive ? 1 : 0,
            'free_delivery_over_amount' => $inHouseAmount,
        ]);
        RequestMemo::flush();
    }

    private function freeDeliveryFor(Cart $row, ?Model $seller): array
    {
        return $this->cartService()->getFreeDeliveryOrderAmount(
            cartGroupId: (string) $row->cart_group_id,
            freeDeliveryCartItem: $row->fresh(),
            seller: $seller,
        );
    }

    private function addInHouseRow(): Cart
    {
        $product = $this->inHouseProduct();
        $customer = $this->customer();

        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $customer->id.'-'.Str::random(5).'-inhouse',
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => 1,
            'price' => self::SUBTOTAL,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => CartService::IN_HOUSE_CART_SELLER_ID,
            'seller_is' => CartService::SELLER_IS_ADMIN,
            'shipping_cost' => self::SHIPPING_COST,
            'shipping_type' => ShippingTypeService::TYPE_PRODUCT_WISE,
        ]);
    }

    private function inHouseProduct(): Model
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
                ->where('added_by', 'admin')
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->first(),
            'in-house retail physical product without variations',
        );

        Product::query()->whereKey($product->id)->update([
            'status' => 1,
            'request_status' => 1,
            'unit_price' => self::SUBTOTAL,
            'discount' => 0,
            'minimum_order_qty' => 1,
            'current_stock' => 100,
            'shipping_cost' => self::SHIPPING_COST,
        ]);

        return $product->fresh();
    }

    private function seller(): Seller
    {
        return $this->requireFixture(Seller::query()->where('status', 'approved')->first(), 'approved seller');
    }

    private function customer(): User
    {
        return User::query()->create([
            'name' => 'Free Delivery',
            'f_name' => 'Free',
            'l_name' => 'Delivery',
            'email' => 'free-delivery-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }

    private function cartService(): CartService
    {
        return app(CartService::class);
    }

    private function orderEditService(): OrderEditService
    {
        return app(OrderEditService::class);
    }
}
