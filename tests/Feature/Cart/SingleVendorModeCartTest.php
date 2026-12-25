<?php

namespace Tests\Feature\Cart;

use App\Builder\CartProvider;
use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\CartService as RetailCartService;
use App\Services\New\ColorService;
use App\Services\New\ShippingTypeService as RetailShippingTypeService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\View\View as ViewInstance;
use Mockery;
use Modules\Builder\app\Services\StorefrontContext;
use Modules\Wholesale\app\Events\CheckoutStateRequestedEvent;
use Modules\Wholesale\app\Services\CartService;
use Modules\Wholesale\app\Services\CheckoutService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\Shipping\ShippingTypeService;
use Modules\Wholesale\app\View\Composers\Web\HeaderCartComposer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class SingleVendorModeCartTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const MODE_SINGLE = 'single';

    private const MODE_MULTI = 'multi';

    private const WHOLESALE_CART_URI = '/api/v6/wholesale/customer/cart';

    private const RETAIL_CART_URI = '/api/v6/customer/cart';

    private const RETAIL_CART_ITEMS_URI = '/api/v6/customer/cart/items';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSetting(type: 'wholesale_feature_status', value: 1);
        $this->useBusinessMode(mode: self::MODE_MULTI);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return [
            'default theme' => ['default'],
            'aster theme' => ['theme_aster'],
        ];
    }

    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_wholesale_cart_page_hides_vendor_rows_in_single_vendor_mode_and_shows_them_again_in_multi_vendor_mode(string $theme): void
    {
        $this->skipUnlessWholesalePublished();
        $this->bootTheme(theme: $theme);
        [$customer, $inHouseProduct, $vendorProduct, $vendorShop] = $this->customerWithMixedWholesaleCart();

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $singleResponse = $this->openWholesaleCartPage(customer: $customer);

        $this->assertSame([$inHouseProduct->id], $this->wholesalePageProductIds(cartGroups: $singleResponse->viewData('cartGroups')));
        $this->assertFalse($singleResponse->viewData('isEmpty'));
        $singleResponse->assertDontSee($vendorShop->name);

        $this->useBusinessMode(mode: self::MODE_MULTI);
        $multiResponse = $this->openWholesaleCartPage(customer: $customer);

        $this->assertSame(
            collect([$inHouseProduct->id, $vendorProduct->id])->sort()->values()->all(),
            collect($this->wholesalePageProductIds(cartGroups: $multiResponse->viewData('cartGroups')))->sort()->values()->all(),
        );
        $multiResponse->assertSee($vendorShop->name);
    }

    public function test_a_wholesale_cart_holding_only_vendor_rows_reads_as_empty_in_single_vendor_mode(): void
    {
        $this->skipUnlessWholesalePublished();
        $customer = $this->newCustomer();
        $vendorProduct = $this->createWholesaleProduct(shop: $this->vendorShop());
        $this->addWholesaleRow(product: $vendorProduct, customer: $customer);

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $cartState = $this->wholesaleCartState(customer: $customer);

        $this->assertTrue($cartState['is_empty']);
        $this->assertSame([], $cartState['groups']);
        $this->assertSame(0, $cartState['item_count']);
        $this->assertSame(0.0, $cartState['summary_amounts']['total']);
        $this->assertSame(1, Cart::query()->where(['customer_id' => $customer->id, 'product_id' => $vendorProduct->id])->count());
    }

    public function test_the_wholesale_header_cart_lists_and_counts_only_in_house_rows_in_single_vendor_mode(): void
    {
        $this->skipUnlessWholesalePublished();
        [$customer, $inHouseProduct] = $this->customerWithMixedWholesaleCart();

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $header = $this->composeWholesaleHeaderCart(customer: $customer);

        $this->assertSame([$inHouseProduct->id], array_column($header['wholesaleHeaderCartItems'], 'product_id'));
        $this->assertSame(1, $header['wholesaleHeaderCartCount']);
        $this->assertSame(1, app(CartService::class)->getItemCount(customerId: $customer->id, guestId: null));

        $this->useBusinessMode(mode: self::MODE_MULTI);

        $this->assertSame(2, $this->composeWholesaleHeaderCart(customer: $customer)['wholesaleHeaderCartCount']);
    }

    public function test_the_wholesale_cart_totals_hold_only_the_in_house_rows_in_single_vendor_mode(): void
    {
        $this->skipUnlessWholesalePublished();
        $customer = $this->newCustomer();
        $inHouseProduct = $this->createWholesaleProduct(shop: null);
        $this->addWholesaleRow(product: $inHouseProduct, customer: $customer);
        $inHouseOnlyTotals = $this->wholesaleCartState(customer: $customer)['summary_amounts'];

        $vendorProduct = $this->createWholesaleProduct(shop: $this->vendorShop());
        $this->addWholesaleRow(product: $vendorProduct, customer: $customer);

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $cartState = $this->wholesaleCartState(customer: $customer);

        $this->assertSame($inHouseOnlyTotals, $cartState['summary_amounts']);
        $this->assertSame([$inHouseProduct->id], $cartState['rows']->pluck('product_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertCount(1, $cartState['groups']);
        $this->assertSame(
            $inHouseOnlyTotals,
            app(CartService::class)->getSummaryAmounts(vendorCarts: $cartState['vendor_carts']),
        );
        $this->assertSame(
            array_values(app(CartService::class)->getCheckedSubtotalByShopName(customerId: $customer->id, guestId: null)),
            [(float) $inHouseOnlyTotals['subtotal'] - (float) $inHouseOnlyTotals['discount']],
        );
        $this->assertSame(
            [$inHouseProduct->id],
            app(CartService::class)->getOwnerProductIds(customerId: $customer->id, guestId: null, productIds: [$inHouseProduct->id, $vendorProduct->id]),
        );
    }

    public function test_the_v6_wholesale_cart_hides_vendor_rows_in_single_vendor_mode(): void
    {
        $this->skipUnlessWholesalePublished();
        [$customer, $inHouseProduct, $vendorProduct] = $this->customerWithMixedWholesaleCart();

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $singleCart = $this->getJson(self::WHOLESALE_CART_URI, [...$this->actingAsCustomer($customer), 'lang' => 'en'])
            ->assertOk()
            ->json('content.data');

        $this->assertSame([$inHouseProduct->id], $this->v6WholesaleProductIds(cart: $singleCart));
        $this->assertSame(1, $singleCart['cart_count']);

        $this->useBusinessMode(mode: self::MODE_MULTI);
        $multiCart = $this->getJson(self::WHOLESALE_CART_URI, [...$this->actingAsCustomer($customer), 'lang' => 'en'])
            ->assertOk()
            ->json('content.data');

        $this->assertContains($vendorProduct->id, $this->v6WholesaleProductIds(cart: $multiCart));
    }

    public function test_a_retail_vendor_product_is_refused_on_web_add_to_cart_in_single_vendor_mode(): void
    {
        $customer = $this->newCustomer();
        $vendorProduct = $this->simpleRetailProduct(addedBy: RetailCartService::SELLER_IS_SELLER);

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson(route('cart.add'), ['id' => $vendorProduct->id, 'quantity' => max(1, (int) $vendorProduct->minimum_order_qty)])
            ->assertOk()
            ->assertJson(['status' => RetailCartService::STATUS_FAILED, 'message' => 'Product is unavailable']);

        $this->assertFalse(Cart::query()->where(['customer_id' => $customer->id, 'product_id' => $vendorProduct->id])->exists());
    }

    public function test_a_retail_vendor_product_is_refused_on_v6_add_to_cart_in_single_vendor_mode(): void
    {
        $customer = $this->newCustomer();
        $vendorProduct = $this->simpleRetailProduct(addedBy: RetailCartService::SELLER_IS_SELLER);

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->postJson(
            self::RETAIL_CART_ITEMS_URI,
            ['id' => $vendorProduct->id, 'quantity' => max(1, (int) $vendorProduct->minimum_order_qty)],
            [...$this->actingAsCustomer($customer), 'lang' => 'en'],
        )
            ->assertNotFound()
            ->assertJsonPath('identical_code', 'cart_product_not_found_404')
            ->assertJsonPath('message', 'Product not found');

        $this->assertFalse(Cart::query()->where(['customer_id' => $customer->id, 'product_id' => $vendorProduct->id])->exists());
    }

    public function test_an_in_house_retail_product_is_still_added_in_single_vendor_mode(): void
    {
        $customer = $this->newCustomer();
        $inHouseProduct = $this->simpleRetailProduct(addedBy: RetailCartService::SELLER_IS_ADMIN);

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $result = app(RetailCartService::class)->addToCart(
            product: $inHouseProduct,
            data: ['id' => $inHouseProduct->id, 'quantity' => max(1, (int) $inHouseProduct->minimum_order_qty)],
            customerId: $customer->id,
            guestId: null,
            isShopClosed: false,
            shippingType: RetailShippingTypeService::TYPE_ORDER_WISE,
            sellerShippingList: null,
        );

        $this->assertNotSame(RetailCartService::REASON_PRODUCT_UNAVAILABLE, $result['reason'] ?? null);
    }

    public function test_the_v6_retail_cart_hides_vendor_rows_in_single_vendor_mode(): void
    {
        $customer = $this->newCustomer();
        [$inHouseProduct, $vendorProduct] = $this->addRetailRows(customer: $customer);

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $singleIds = collect($this->getJson(self::RETAIL_CART_URI, [...$this->actingAsCustomer($customer), 'lang' => 'en'])->assertOk()->json('content.data'))
            ->pluck('product_id')->map(fn ($id): int => (int) $id)->all();

        $this->assertSame([$inHouseProduct->id], $singleIds);

        $this->useBusinessMode(mode: self::MODE_MULTI);
        $multiIds = collect($this->getJson(self::RETAIL_CART_URI, [...$this->actingAsCustomer($customer), 'lang' => 'en'])->assertOk()->json('content.data'))
            ->pluck('product_id')->map(fn ($id): int => (int) $id)->all();

        $this->assertContains($vendorProduct->id, $multiIds);
    }

    public function test_the_builder_cart_lists_and_counts_only_in_house_rows_in_single_vendor_mode(): void
    {
        if (! class_exists(StorefrontContext::class)) {
            $this->markTestSkipped('Builder addon is not installed.');
        }

        $customer = $this->newCustomer();
        [$inHouseProduct] = $this->addRetailRows(customer: $customer);

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $cartProvider = $this->builderCartProvider(customer: $customer);

        $this->assertSame(1, $cartProvider->count());
        $this->assertSame([$inHouseProduct->id], array_column($cartProvider->list()['items'], 'item_id'));

        $this->useBusinessMode(mode: self::MODE_MULTI);

        $this->assertSame(2, $this->builderCartProvider(customer: $customer)->count());
    }

    private function useBusinessMode(string $mode): void
    {
        $this->pinBusinessSetting(type: 'business_mode', value: $mode);
        Cache::flush();
        RequestMemo::flush();
    }

    private function skipUnlessWholesalePublished(): void
    {
        if (! addon_published_status(moduleName: 'Wholesale')) {
            $this->markTestSkipped('Wholesale addon is not published.');
        }
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    /** @return array{0: User, 1: Model, 2: Model, 3: Shop} */
    private function customerWithMixedWholesaleCart(): array
    {
        $customer = $this->newCustomer();
        $vendorShop = $this->vendorShop();
        $inHouseProduct = $this->createWholesaleProduct(shop: null);
        $vendorProduct = $this->createWholesaleProduct(shop: $vendorShop);

        $this->addWholesaleRow(product: $inHouseProduct, customer: $customer);
        $this->addWholesaleRow(product: $vendorProduct, customer: $customer);

        return [$customer, $inHouseProduct, $vendorProduct, $vendorShop];
    }

    private function openWholesaleCartPage(User $customer): TestResponse
    {
        return $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('wholesale.shop-cart'))
            ->assertOk();
    }

    /**
     * @param  array<int, array<string, mixed>>  $cartGroups
     * @return array<int, int>
     */
    private function wholesalePageProductIds(array $cartGroups): array
    {
        return collect($cartGroups)
            ->flatMap(static fn (array $group): array => $group['items'])
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $cart
     * @return array<int, int>
     */
    private function v6WholesaleProductIds(array $cart): array
    {
        return collect($cart['cart_groups'])
            ->flatMap(static fn (array $group): array => $group['items'])
            ->map(fn (array $item): int => (int) $item['product_id'])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function wholesaleCartState(User $customer): array
    {
        $event = new CheckoutStateRequestedEvent(
            customerId: $customer->id,
            guestId: null,
            selections: app(CheckoutService::class)->getCheckoutSelectionsFromRequest(requestInput: []),
        );

        event($event);

        return $event->cartState;
    }

    /** @return array<string, mixed> */
    private function composeWholesaleHeaderCart(User $customer): array
    {
        $this->actingAs($customer, 'customer');
        $composed = [];
        $view = Mockery::mock(ViewInstance::class);
        $view->shouldReceive('with')->andReturnUsing(function (array $data) use (&$composed, $view) {
            $composed = $data;

            return $view;
        });

        $this->app->forgetInstance(HeaderCartComposer::class);
        $this->app->make(HeaderCartComposer::class)->compose($view);

        return $composed;
    }

    private function builderCartProvider(User $customer): CartProvider
    {
        $context = new StorefrontContext;
        $context->setShopper(userId: $customer->id, guestId: null);

        return app()->make(CartProvider::class, ['context' => $context]);
    }

    private function addWholesaleRow(Model $product, User $customer): Cart
    {
        $wholesaleProduct = $this->reloadWholesaleProduct(product: $product);
        $quantity = max(1, (int) $wholesaleProduct->minimum_order_qty);

        return app(CartService::class)->addWholesaleItem(
            product: $wholesaleProduct,
            quote: app(ProductWholesaleService::class)->getPriceQuote(
                $wholesaleProduct,
                [],
                $quantity,
                app(ColorService::class)->getCachedNameMap(),
            ),
            customerId: $customer->id,
            guestId: null,
            selection: [],
            shippingType: ShippingTypeService::TYPE_ORDER_WISE,
            shippingCost: 0.0,
        );
    }

    private function createWholesaleProduct(?Shop $shop): Model
    {
        $service = app(ProductWholesaleService::class);
        $product = $service->create(
            addedBy: $shop === null ? ProductWholesaleService::ADDED_BY_ADMIN : ProductWholesaleService::ADDED_BY_SELLER,
            userId: $shop === null ? null : (int) $shop->seller_id,
            shopId: $shop === null ? 0 : (int) $shop->id,
            data: [
                'lang' => ['en'],
                'name' => ['Single vendor mode cart fixture'],
                'description' => ['Single vendor mode cart fixture'],
                'code' => 'WSSVM'.random_int(10000, 99999),
                'category_id' => $this->wholesaleCategoryId(),
                'unit' => 'pc',
                'shipping_cost' => 0,
                'discount' => 0,
                'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
                'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
                'minimum_order_qty' => 10,
                'current_stock' => 1000,
                'quantity_based_price' => 1,
                'tier_min_qty' => [10],
                'tier_max_qty' => [''],
                'tier_unit_price' => [50],
            ],
            colorNames: [],
        );

        $service->updateStatus($product->id, true);
        Product::query()->whereKey($product->id)->update(['request_status' => ProductWholesaleService::REQUEST_STATUS_APPROVED]);

        return $this->reloadWholesaleProduct(product: $product);
    }

    private function reloadWholesaleProduct(Model $product): Model
    {
        return app(ProductWholesaleService::class)->findUnscoped($product->id, ['wholesaleDetail', 'stocks', 'taxVats.tax', 'category.taxVats.tax']);
    }

    private function wholesaleCategoryId(): int
    {
        return (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }

    private function vendorShop(): Shop
    {
        $shop = $this->requireFixture(
            Shop::query()->whereHas('seller', fn (Builder $query) => $query->where('status', 'approved'))->orderBy('id')->first(),
            'approved seller with a shop',
        );
        Shop::query()->whereKey($shop->id)->update(['vacation_status' => 0, 'temporary_close' => 0]);

        return $shop->fresh();
    }

    /** @return array{0: Model, 1: Model} */
    private function addRetailRows(User $customer): array
    {
        $inHouseProduct = $this->simpleRetailProduct(addedBy: RetailCartService::SELLER_IS_ADMIN);
        $vendorProduct = $this->simpleRetailProduct(addedBy: RetailCartService::SELLER_IS_SELLER);

        $this->addRetailRow(customer: $customer, product: $inHouseProduct, sellerId: RetailCartService::IN_HOUSE_CART_SELLER_ID);
        $this->addRetailRow(customer: $customer, product: $vendorProduct, sellerId: (int) $vendorProduct->user_id);

        return [$inHouseProduct, $vendorProduct];
    }

    private function simpleRetailProduct(string $addedBy): Model
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where(['product_type' => RetailCartService::PRODUCT_TYPE_PHYSICAL, 'added_by' => $addedBy])
                ->when($addedBy === RetailCartService::SELLER_IS_SELLER, fn (Builder $query) => $query->whereIn(
                    'user_id',
                    Seller::query()->where('status', 'approved')->whereHas('shop')->select('id'),
                ))
                ->where(fn (Builder $builder) => $builder->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $builder) => $builder->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->where('unit_price', '>', 0)
                ->orderBy('id')
                ->first(),
            'retail physical '.$addedBy.' product without variations',
        );

        Product::query()->whereKey($product->id)->update(['status' => 1, 'request_status' => 1, 'current_stock' => 100]);

        return $product->fresh();
    }

    private function addRetailRow(User $customer, Model $product, int $sellerId): Cart
    {
        return Cart::query()->forceCreate([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => RetailCartService::CUSTOMER,
            'cart_group_id' => $customer->id.'-svm-'.$product->added_by.$sellerId,
            'product_id' => $product->id,
            'product_type' => RetailCartService::PRODUCT_TYPE_PHYSICAL,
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
            'seller_id' => $sellerId,
            'seller_is' => $product->added_by,
            'shipping_cost' => 0,
            'shipping_type' => RetailShippingTypeService::TYPE_ORDER_WISE,
        ]);
    }

    private function newCustomer(): User
    {
        return User::query()->create([
            'f_name' => 'Single',
            'l_name' => 'Vendor',
            'email' => 'single-vendor-cart-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }
}
