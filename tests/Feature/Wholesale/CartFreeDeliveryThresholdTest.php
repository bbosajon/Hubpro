<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\ColorService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Modules\Wholesale\app\Services\CartService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\Shipping\ShippingTypeService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class CartFreeDeliveryThresholdTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresWholesaleAddon;

    private const QUANTITY = 60;

    private const SUBTOTAL = 2400.0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_a_vendor_group_below_the_admin_threshold_keeps_its_shipping_charge(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', vendorThreshold: 5000, inHouseThreshold: 1);
        $shop = $this->sellerShop();
        $row = $this->addRow(product: $this->createProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER, userId: (int) $shop->seller_id, shopId: (int) $shop->id));

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: $shop->seller);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertEqualsWithDelta(5000.0 - self::SUBTOTAL, (float) $freeDelivery['amount_need'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_an_in_house_group_reads_the_order_settings_threshold_when_admin_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', vendorThreshold: 5000, inHouseThreshold: 1);
        $row = $this->addRow(product: $this->createProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN, userId: null, shopId: 0));

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertEqualsWithDelta(5000.0 - self::SUBTOTAL, (float) $freeDelivery['amount_need'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_an_in_house_group_ignores_the_in_house_setup_when_admin_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'admin', vendorThreshold: 1, inHouseThreshold: 5000, isInHouseActive: false);
        $row = $this->addRow(product: $this->createProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN, userId: null, shopId: 0));

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(1.0, (float) $freeDelivery['amount'], 0.0001);
    }

    public function test_an_in_house_group_reads_the_in_house_setup_when_each_shop_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'seller', vendorThreshold: 1, inHouseThreshold: 5000);
        $row = $this->addRow(product: $this->createProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN, userId: null, shopId: 0));

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_an_in_house_group_gets_no_free_delivery_when_its_setup_is_off_and_each_shop_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'seller', vendorThreshold: 1, inHouseThreshold: 1, isInHouseActive: false);
        $row = $this->addRow(product: $this->createProduct(addedBy: ProductWholesaleService::ADDED_BY_ADMIN, userId: null, shopId: 0));

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: null);

        $this->assertSame(0, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    public function test_a_vendor_group_reads_its_own_threshold_when_each_shop_is_responsible(): void
    {
        $this->pinFreeDelivery(responsibility: 'seller', vendorThreshold: 1, inHouseThreshold: 1);
        $shop = $this->sellerShop();
        $shop->seller->forceFill(['wholesale_free_delivery_status' => 1, 'wholesale_free_delivery_over_amount' => 5000])->save();
        $row = $this->addRow(product: $this->createProduct(addedBy: ProductWholesaleService::ADDED_BY_SELLER, userId: (int) $shop->seller_id, shopId: (int) $shop->id));

        $freeDelivery = $this->freeDeliveryFor(row: $row, seller: $shop->seller);

        $this->assertSame(1, (int) $freeDelivery['status']);
        $this->assertEqualsWithDelta(5000.0, (float) $freeDelivery['amount'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $freeDelivery['shipping_cost_saved'], 0.0001);
    }

    private function pinFreeDelivery(string $responsibility, float $vendorThreshold, float $inHouseThreshold, bool $isInHouseActive = true): void
    {
        $this->pinBusinessSettings(settings: [
            'wholesale_free_delivery_status' => 1,
            'wholesale_free_delivery_responsibility' => $responsibility,
            'wholesale_free_delivery_over_amount_seller' => $vendorThreshold,
            'wholesale_inhouse_free_delivery_status' => $isInHouseActive ? 1 : 0,
            'wholesale_free_delivery_over_amount' => $inHouseThreshold,
        ]);
        RequestMemo::flush();
    }

    private function freeDeliveryFor(Cart $row, ?Model $seller): array
    {
        return $this->cartService()->getFreeDeliveryOrderAmount(
            cartGroupId: (string) $row->cart_group_id,
            freeDeliveryCartItem: $row->fresh(),
            seller: $seller?->fresh(),
        );
    }

    private function addRow(Model $product): Cart
    {
        $reloaded = $this->reload(productId: $product->id);

        return $this->cartService()->addWholesaleItem(
            product: $reloaded,
            quote: $this->productService()->getPriceQuote($reloaded, [], self::QUANTITY, app(ColorService::class)->getCachedNameMap()),
            customerId: $this->customer()->id,
            guestId: null,
            selection: [],
            shippingType: ShippingTypeService::TYPE_CATEGORY_WISE,
            shippingCost: 0.0,
        );
    }

    private function createProduct(string $addedBy, ?int $userId, int $shopId): Model
    {
        $product = $this->productService()->create(
            addedBy: $addedBy,
            userId: $userId,
            shopId: $shopId,
            data: [
                'lang' => ['en'],
                'name' => ['Wholesale free delivery threshold fixture'],
                'description' => ['Wholesale free delivery threshold fixture'],
                'code' => 'WSFDT'.random_int(10000, 99999),
                'category_id' => $this->categoryId(),
                'unit' => 'pc',
                'shipping_cost' => 0,
                'discount' => 0,
                'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
                'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
                'minimum_order_qty' => 10,
                'current_stock' => 1000,
                'quantity_based_price' => 1,
                'tier_min_qty' => [10, 50],
                'tier_max_qty' => ['49', ''],
                'tier_unit_price' => [50, 40],
            ],
            colorNames: [],
        );

        $this->productService()->updateStatus($product->id, true);
        Product::query()->whereKey($product->id)->update(['request_status' => ProductWholesaleService::REQUEST_STATUS_APPROVED]);

        return $this->reload(productId: $product->id);
    }

    private function reload(int $productId): Model
    {
        return $this->productService()->findUnscoped($productId, ['wholesaleDetail', 'stocks', 'taxVats.tax', 'category.taxVats.tax']);
    }

    private function sellerShop(): Shop
    {
        return $this->requireFixture(
            Shop::query()->whereHas('seller', fn (Builder $query) => $query->where('status', 'approved'))->with('seller')->first(),
            'approved seller with a shop',
        );
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->first(), 'active customer');
    }

    private function categoryId(): int
    {
        return (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }

    private function cartService(): CartService
    {
        return app(CartService::class);
    }

    private function productService(): ProductWholesaleService
    {
        return app(ProductWholesaleService::class);
    }
}
