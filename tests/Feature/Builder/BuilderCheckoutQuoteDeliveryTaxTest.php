<?php

namespace Tests\Feature\Builder;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\CartShipping;
use App\Models\Product;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\ShippingTypeService;
use App\Utils\CartManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Modules\Builder\app\Contracts\CheckoutProvider as CheckoutProviderContract;
use Modules\Builder\app\Services\StorefrontContext;
use Modules\Builder\app\ValueObjects\Storefront\CheckoutQuoteDTO;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Concerns\PinsDeliveryChargeTax;
use Tests\TestCase;

class BuilderCheckoutQuoteDeliveryTaxTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use PinsDeliveryChargeTax;

    private const SHIPPING_COST = 25;

    protected function setUp(): void
    {
        parent::setUp();

        CartManager::resetCartRequestCache();
    }

    public function test_the_quote_sends_the_delivery_charge_tax_apart_from_the_item_tax_and_keeps_the_total(): void
    {
        $quote = $this->quoteForShippedCart(shippingCost: self::SHIPPING_COST);
        $discountedSubtotal = $quote->itemPrice - $quote->itemDiscount;

        $this->assertEqualsWithDelta(2.0, $quote->deliveryFeeTax, 0.01);
        $this->assertEqualsWithDelta($discountedSubtotal * 0.15, $quote->tax, 0.01);
        $this->assertEqualsWithDelta($discountedSubtotal + $quote->tax + $quote->deliveryFeeTax + self::SHIPPING_COST, $quote->total, 0.01);
        $this->assertSame($quote->deliveryFeeTax, $quote->toArray()['deliveryFeeTax']);
    }

    public function test_the_quote_carries_no_delivery_charge_tax_without_a_delivery_fee(): void
    {
        $quote = $this->quoteForShippedCart(shippingCost: 0);

        $this->assertSame(0.0, $quote->deliveryFeeTax);
        $this->assertEqualsWithDelta($quote->itemPrice - $quote->itemDiscount + $quote->tax, $quote->total, 0.01);
    }

    private function quoteForShippedCart(float $shippingCost): CheckoutQuoteDTO
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::RETAIL, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $this->pinBusinessSettings(['shipping_method' => 'inhouse_shipping', 'free_delivery_status' => 0]);
        ShippingType::query()->where(['seller_id' => CartService::ADMIN_SHIPPING_SELLER_ID, 'context' => BusinessModule::RETAIL])->delete();
        ShippingType::query()->create(['seller_id' => CartService::ADMIN_SHIPPING_SELLER_ID, 'context' => BusinessModule::RETAIL, 'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE]);

        $customer = $this->customer();
        $product = $this->retailProduct();
        $cartGroupId = $customer->id.'-'.Str::random(5).'-inhouse';

        Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => CartService::CUSTOMER,
            'cart_group_id' => $cartGroupId,
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => max(1, (int) $product->minimum_order_qty),
            'price' => (float) $product->unit_price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => CartService::IN_HOUSE_CART_SELLER_ID,
            'seller_is' => 'admin',
            'shop_info' => 'In-house',
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
        CartShipping::query()->create(['cart_group_id' => $cartGroupId, 'shipping_method_id' => 1, 'shipping_cost' => $shippingCost]);

        $this->actingAs($customer, 'customer');
        $this->app->make(StorefrontContext::class)->setShopper(userId: (int) $customer->id, guestId: null);
        CartManager::resetCartRequestCache();

        return $this->app->make(CheckoutProviderContract::class)->quote(scope: null, customerId: (int) $customer->id, state: []);
    }

    private function retailProduct(): Model
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
                ->where('added_by', 'admin')
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->where('unit_price', '>', 0)
                ->first(),
            'in-house retail physical product without variations',
        );

        Product::query()->whereKey($product->id)->update(['status' => 1, 'request_status' => 1, 'current_stock' => 100]);

        return Product::query()->findOrFail($product->id);
    }

    private function customer(): User
    {
        return User::query()->create([
            'name' => 'Builder Delivery Tax',
            'f_name' => 'Builder',
            'l_name' => 'Tax',
            'email' => 'builder-delivery-tax-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }
}
