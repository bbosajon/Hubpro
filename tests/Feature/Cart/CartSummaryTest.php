<?php

namespace Tests\Feature\Cart;

use App\Enums\BusinessModule;
use App\Models\BusinessSetting;
use App\Models\Cart;
use App\Models\CartShipping;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\ReferralCustomer;
use App\Models\Seller;
use App\Models\ShippingType;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\CartService;
use App\Services\New\ReferralCustomerService;
use App\Services\New\ShippingTypeService;
use App\Utils\CartManager;
use App\Utils\CustomerManager;
use App\Utils\OrderManager;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use ReflectionClass;
use Symfony\Component\Process\Process;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsDeliveryChargeTax;
use Tests\TestCase;

class CartSummaryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsDeliveryChargeTax;

    private const FIGURE_TOLERANCE = 0.0001;

    private const FRESH_PROCESS_FLAG = 'CART_SUMMARY_FRESH_PROCESS';

    private const ENVIRONMENT_KEYS = ['DB_CONNECTION', 'DB_TEST_DATABASE', 'APP_URL', 'APP_DEBUG', 'MAIL_MAILER'];

    private const COUPON_DISCOUNT = 5;

    private const COUPON_CODE = 'SUMMARY-TEST';

    private const REFERRAL_PERCENTAGE = 10;

    private const HEADER_VIEW_FILES = [
        'resources/themes/default/layouts/front-end/partials/_cart.blade.php',
        'resources/themes/theme_aster/theme-views/layouts/partials/_cart.blade.php',
        'resources/themes/theme_aster/theme-views/layouts/partials/_app-bar-common.blade.php',
    ];

    /**
     * @var array<int, string>
     */
    private array $cartWrites = [];

    /**
     * @var array<string, array{server: mixed, env: mixed}>
     */
    private array $environmentBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT_KEYS as $key) {
            $this->environmentBackup[$key] = [
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
            ];
        }

        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        CartManager::resetCartRequestCache();
        View::composer('*', WebConfigComposer::class);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->environmentBackup as $key => $values) {
            $this->restoreEnvironmentValue(bucket: $_SERVER, key: $key, value: $values['server']);
            $this->restoreEnvironmentValue(bucket: $_ENV, key: $key, value: $values['env']);
        }
    }

    public function test_header_cart_summary_is_read_only_and_does_not_refresh_prices(): void
    {
        $customer = $this->customer();
        $row = $this->addInHouseRow(customer: $customer, staleOffset: 50);
        $storedPrice = (float) $row->fresh()->price;
        $this->listenForCartWrites();

        $summary = $this->cartService()->getHeaderCartSummary(customerId: $customer->id, guestId: null);

        $this->assertSame([], $this->cartWrites);
        $this->assertSame(1, $summary['item_count']);
        $this->assertEqualsWithDelta($storedPrice, (float) $row->fresh()->price, self::FIGURE_TOLERANCE);
        $this->assertArrayHasKey($row->id, $summary['current_stocks']);
        $this->assertArrayHasKey($row->id, $summary['purchasable_items']);
    }

    public function test_header_cart_summary_is_empty_without_an_owner(): void
    {
        $summary = $this->cartService()->getHeaderCartSummary(customerId: null, guestId: null);

        $this->assertSame(0, $summary['item_count']);
        $this->assertEqualsWithDelta(0, $summary['subtotal'], self::FIGURE_TOLERANCE);
        $this->assertSame([], $summary['current_stocks']);
    }

    public function test_cart_summary_reprices_in_memory_and_writes_nothing(): void
    {
        $customer = $this->customer();
        $product = $this->retailProduct();
        $row = $this->addInHouseRow(customer: $customer, staleOffset: 50);
        $storedPrice = (float) $row->fresh()->price;
        $this->listenForCartWrites();

        $summary = $this->cartService()->getCartSummary(customerId: $customer->id, sessionGuestId: null, requestGuestId: null);

        $this->assertSame([], $this->cartWrites);
        $this->assertEqualsWithDelta($storedPrice, (float) $row->fresh()->price, self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) $product->unit_price, (float) $summary['items']->firstWhere('id', $row->id)->price, self::FIGURE_TOLERANCE);
    }

    public function test_cart_summary_is_empty_without_an_owner(): void
    {
        $summary = $this->cartService()->getCartSummary(customerId: null, sessionGuestId: null, requestGuestId: null);

        $this->assertTrue($summary['items']->isEmpty());
        $this->assertSame([], $summary['groups']);
        $this->assertEqualsWithDelta(0, $summary['grand_total'], self::FIGURE_TOLERANCE);
    }

    public function test_storefront_get_with_a_cart_issues_no_cart_writes(): void
    {
        foreach (self::HEADER_VIEW_FILES as $headerViewFile) {
            if (str_contains(file_get_contents(base_path($headerViewFile)), 'CartManager')) {
                $this->markTestSkipped('The header cart view still calls CartManager until the theme views read headerCartSummary.');
            }
        }

        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 50);
        $this->listenForCartWrites();

        $response = $this->actingAs($customer, 'customer')->get(route('home'));

        if ($response->getStatusCode() === 404) {
            $this->markTestSkipped('The storefront routes are not served in this environment.');
        }

        $response->assertOk();
        $this->assertSame([], $this->cartWrites);
    }

    public function test_cart_summary_matches_legacy_for_a_stale_in_house_cart(): void
    {
        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 50);
        $this->seedReferralDiscount(customer: $customer);

        $summary = $this->assertSummaryMatchesLegacy(customer: $customer, guestId: null, withReferral: true);

        $this->assertGreaterThan(0, (float) $summary['referral_discount']);
    }

    public function test_cart_summary_matches_legacy_for_an_in_house_and_vendor_cart(): void
    {
        [$seller, $product] = $this->sellerRetailProduct();
        $customer = $this->customer();
        $this->setBusinessSetting(type: 'shipping_method', value: CartService::SHIPPING_METHOD_SELLERWISE);
        $this->useShippingType(sellerId: (int) $seller->id, shippingType: ShippingTypeService::TYPE_PRODUCT_WISE);
        Product::query()->whereKey($product->id)->update(['shipping_cost' => 25]);
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->addVendorRow(customer: $customer, product: $product->fresh(), seller: $seller, staleOffset: 10);
        $this->seedReferralDiscount(customer: $customer);

        $summary = $this->assertSummaryMatchesLegacy(customer: $customer, guestId: null, couponDiscount: self::COUPON_DISCOUNT, withReferral: true);

        $this->assertEqualsWithDelta(self::COUPON_DISCOUNT, (float) $summary['coupon_discount'], self::FIGURE_TOLERANCE);
        $this->assertGreaterThan(0, (float) $summary['referral_discount']);
        $this->assertGreaterThan(0, (float) $summary['shipping_cost_payable']);
    }

    public function test_cart_summary_matches_legacy_for_an_in_house_group_below_the_minimum_order(): void
    {
        if (! $this->isFreshProcess()) {
            $this->assertFreshProcessPasses(testMethod: __FUNCTION__);

            return;
        }

        [$seller, $product] = $this->sellerRetailProduct();
        $customer = $this->customer();
        $inHouseProduct = $this->retailProduct();
        Product::query()->whereKey($inHouseProduct->id)->update(['unit_price' => 10]);
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->addVendorRow(customer: $customer, product: $product, seller: $seller, staleOffset: 0);

        $summary = $this->assertSummaryMatchesLegacy(customer: $customer, guestId: null);

        $failedGroups = collect($summary['groups'])->filter(fn (array $group): bool => $group['minimum_order']['status'] === CartService::STATUS_FAILED);
        $this->assertCount(1, $failedGroups);
    }

    public function test_cart_summary_matches_legacy_for_a_vendor_with_free_delivery(): void
    {
        if (! $this->isFreshProcess()) {
            $this->assertFreshProcessPasses(testMethod: __FUNCTION__);

            return;
        }

        [$seller, $product] = $this->sellerRetailProduct();
        $customer = $this->customer();
        $this->setBusinessSetting(type: 'shipping_method', value: CartService::SHIPPING_METHOD_SELLERWISE);
        $this->enableFreeDelivery(responsibility: 'seller');
        Seller::query()->whereKey($seller->id)->update(['free_delivery_status' => 1, 'free_delivery_over_amount' => 1]);
        $this->useShippingType(sellerId: (int) $seller->id, shippingType: ShippingTypeService::TYPE_PRODUCT_WISE);
        Product::query()->whereKey($product->id)->update(['shipping_cost' => 40]);
        $this->addVendorRow(customer: $customer, product: $product->fresh(), seller: $seller, staleOffset: 0);

        $this->assertSame(1, (int) getWebConfig(name: 'free_delivery_status'));

        $summary = $this->assertSummaryMatchesLegacy(customer: $customer, guestId: null);

        $this->assertGreaterThan(0, (float) $summary['shipping_cost_saved']);
        $this->assertEqualsWithDelta((float) $summary['shipping_cost'] - (float) $summary['shipping_cost_saved'], (float) $summary['shipping_cost_payable'], self::FIGURE_TOLERANCE);
    }

    public function test_cart_summary_matches_legacy_for_an_in_house_group_with_free_delivery(): void
    {
        if (! $this->isFreshProcess()) {
            $this->assertFreshProcessPasses(testMethod: __FUNCTION__);

            return;
        }

        $customer = $this->customer();
        $inHouseProduct = $this->retailProduct();
        $this->enableFreeDelivery(responsibility: 'seller');
        $this->useShippingType(sellerId: CartService::ADMIN_SHIPPING_SELLER_ID, shippingType: ShippingTypeService::TYPE_PRODUCT_WISE);
        Product::query()->whereKey($inHouseProduct->id)->update(['unit_price' => 2000, 'shipping_cost' => 40]);
        $this->addInHouseRow(customer: $customer, staleOffset: 0);

        $this->assertSame(1, (int) getWebConfig(name: 'free_delivery_status'));

        $summary = $this->assertSummaryMatchesLegacy(customer: $customer, guestId: null);

        $this->assertGreaterThan(0, (float) $summary['shipping_cost_saved']);
        $this->assertEqualsWithDelta((float) $summary['shipping_cost'] - (float) $summary['shipping_cost_saved'], (float) $summary['shipping_cost_payable'], self::FIGURE_TOLERANCE);
    }

    public function test_free_delivery_is_not_granted_half_a_unit_below_the_threshold(): void
    {
        if (! $this->isFreshProcess()) {
            $this->assertFreshProcessPasses(testMethod: __FUNCTION__);

            return;
        }

        $customer = $this->customer();
        $inHouseProduct = $this->retailProduct();
        $this->enableFreeDelivery(responsibility: 'admin');
        $this->setBusinessSetting(type: 'free_delivery_over_amount_seller', value: 1000);
        $this->useShippingType(sellerId: CartService::ADMIN_SHIPPING_SELLER_ID, shippingType: ShippingTypeService::TYPE_PRODUCT_WISE);
        Product::query()->whereKey($inHouseProduct->id)->update(['unit_price' => 999.5, 'minimum_order_qty' => 1, 'shipping_cost' => 40, 'discount' => 0]);
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->actingAs($customer, 'customer');

        $summary = $this->cartService()->getCartSummary(customerId: $customer->id, sessionGuestId: null, requestGuestId: null);

        $this->assertEqualsWithDelta(0, (float) $summary['shipping_cost_saved'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) $summary['shipping_cost'], (float) $summary['shipping_cost_payable'], self::FIGURE_TOLERANCE);
    }

    public function test_a_free_delivery_coupon_on_one_group_keeps_the_free_delivery_threshold_of_another(): void
    {
        if (! $this->isFreshProcess()) {
            $this->assertFreshProcessPasses(testMethod: __FUNCTION__);

            return;
        }

        $customer = $this->customer();
        $inHouseProduct = $this->retailProduct();
        [$seller, $vendorProduct] = $this->sellerRetailProduct();
        $this->enableFreeDelivery(responsibility: 'seller');
        Seller::query()->whereKey($seller->id)->update(['free_delivery_status' => 0]);
        $this->useShippingType(sellerId: CartService::ADMIN_SHIPPING_SELLER_ID, shippingType: ShippingTypeService::TYPE_PRODUCT_WISE);
        Product::query()->whereKey($inHouseProduct->id)->update(['unit_price' => 2000, 'shipping_cost' => 40]);
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $vendorRow = $this->addVendorRow(customer: $customer, product: $vendorProduct, seller: $seller, staleOffset: 0);
        $this->actingAs($customer, 'customer');

        $withoutCoupon = $this->cartService()->getCartSummary(customerId: $customer->id, sessionGuestId: null, requestGuestId: null);
        $withCoupon = $this->cartService()->getCartSummary(
            customerId: $customer->id,
            sessionGuestId: null,
            requestGuestId: null,
            groupCouponDiscounts: [$vendorRow->cart_group_id => ['discount' => 0, 'coupon_bearer' => 'seller', 'coupon_code' => self::COUPON_CODE, 'coupon_type' => 'free_delivery']],
            couponType: 'free_delivery',
        );

        $this->assertGreaterThan(0, (float) $withoutCoupon['shipping_cost_saved']);
        $this->assertEqualsWithDelta((float) $withoutCoupon['shipping_cost_saved'], (float) $withCoupon['shipping_cost_saved'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) $withCoupon['shipping_cost'] - (float) $withCoupon['shipping_cost_saved'], (float) $withCoupon['shipping_cost_payable'], self::FIGURE_TOLERANCE);
    }

    public function test_cart_summary_matches_legacy_for_a_guest_cart(): void
    {
        $guestId = (string) random_int(900000, 999999);
        $this->withSession(['guest_id' => $guestId]);
        $this->addInHouseRow(customer: null, staleOffset: 50, guestId: $guestId);

        $this->assertSummaryMatchesLegacy(customer: null, guestId: $guestId);
    }

    public function test_composers_expose_the_header_and_order_summary_figures(): void
    {
        $customer = $this->customer();
        $row = $this->addInHouseRow(customer: $customer, staleOffset: 50);
        $this->actingAs($customer, 'customer');
        $this->listenForCartWrites();

        $headerViews = ['layouts.front-end.partials._cart', 'theme-views.layouts.partials._cart', 'theme-views.layouts.partials._app-bar'];
        $orderSummaryViews = ['web-views.partials._order-summary', 'theme-views.partials._order-summery', 'web-views.cart._cart-details', 'theme-views.cart.cart-details'];

        foreach ($headerViews as $viewName) {
            $view = view($viewName);
            app('view')->callComposer($view);

            $this->assertSame(1, $view->getData()['headerCartSummary']['item_count']);
        }

        foreach ($orderSummaryViews as $viewName) {
            $view = view($viewName);
            app('view')->callComposer($view);

            $this->assertTrue($view->getData()['cartSummary']['items']->contains('id', $row->id));
        }

        $this->assertSame([], $this->cartWrites);
    }

    public function test_the_order_summary_ignores_a_stale_coupon_discount_left_in_the_session(): void
    {
        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->actingAs($customer, 'customer');
        session(['coupon_code' => 'NO-SUCH-COUPON', 'coupon_discount' => 50, 'coupon_type' => 'discount_on_purchase']);

        $view = view('web-views.partials._order-summary');
        app('view')->callComposer($view);
        $summary = $view->getData()['cartSummary'];

        $this->assertEqualsWithDelta(0, (float) $summary['coupon_discount'], self::FIGURE_TOLERANCE);
    }

    public function test_the_order_summary_names_the_applied_coupon_and_offers_its_removal(): void
    {
        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->actingAs($customer, 'customer');
        $this->applyInHouseCoupon(discount: self::COUPON_DISCOUNT);
        session(['coupon_discount' => self::COUPON_DISCOUNT, 'local' => 'en']);

        foreach (['web-views.partials._order-summary', 'theme-views.partials._order-summery'] as $viewName) {
            app('request')->attributes->remove('cart_order_summary');
            $html = view($viewName)->render();

            $this->assertStringContainsString(self::COUPON_CODE, $html, $viewName);
            $this->assertStringContainsString(route('coupon.remove'), $html, $viewName);
            $this->assertStringNotContainsString('id="promo-code"', $html, $viewName);
            $this->assertCouponRowFollowsSubtotal(html: $html, viewName: $viewName);
        }
    }

    private function assertLabelsAppearInOrder(string $text, array $labels, string $viewName): void
    {
        $position = 0;

        foreach ($labels as $label) {
            $found = stripos($text, ' '.$label.' ', $position);
            $this->assertNotFalse($found, $viewName.': '.$label);
            $position = $found + strlen($label);
        }
    }

    private function assertCouponRowFollowsSubtotal(string $html, string $viewName): void
    {
        $subtotalPosition = stripos($html, '>Subtotal<');
        $this->assertNotFalse($subtotalPosition, $viewName);
        $couponPosition = stripos($html, 'Coupon discount', $subtotalPosition);
        $shippingPosition = stripos($html, '>Shipping<', $subtotalPosition);

        $this->assertNotFalse($couponPosition, $viewName);
        $this->assertNotFalse($shippingPosition, $viewName);
        $this->assertLessThan($shippingPosition, $couponPosition, $viewName);
    }

    public function test_a_coupon_turned_off_after_it_was_applied_is_reported_and_the_coupon_field_returns(): void
    {
        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->actingAs($customer, 'customer');
        $this->applyInHouseCoupon(discount: self::COUPON_DISCOUNT);
        session(['coupon_discount' => self::COUPON_DISCOUNT, 'coupon_type' => 'discount_on_purchase', 'local' => 'en']);
        Coupon::query()->where('code', self::COUPON_CODE)->update(['status' => 0]);

        $view = view('theme-views.partials._order-summery');
        app('view')->callComposer($view);
        $summary = $view->getData()['cartSummary'];

        $this->assertNull($summary['coupon_code']);
        $this->assertSame(self::COUPON_CODE, $summary['rejected_coupon_code']);

        foreach (['web-views.partials._order-summary', 'theme-views.partials._order-summery'] as $viewName) {
            $html = view($viewName)->render();

            $this->assertStringContainsString('Coupon '.self::COUPON_CODE.' is no longer valid', $html, $viewName);
            $this->assertStringContainsString('name="code"', $html, $viewName);
            $this->assertStringNotContainsString(route('coupon.remove'), $html, $viewName);
        }
    }

    public function test_the_order_summary_shows_the_product_and_delivery_charge_tax_as_one_tax_row_in_both_themes(): void
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::RETAIL, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $customer = $this->orderWiseShippedCustomer(shippingCost: 25);
        $summary = $this->cartService()->getCartSummary(customerId: $customer->id, sessionGuestId: null, requestGuestId: null);
        $discountedSubtotal = (float) $summary['subtotal'] - (float) $summary['discount_on_product'];

        $this->assertEqualsWithDelta(2.0, (float) $summary['shipping_cost_tax'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($discountedSubtotal * 0.15, (float) $summary['item_tax'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) $summary['item_tax'] + 2.0, (float) $summary['tax'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($discountedSubtotal + (float) $summary['tax'] + 25, (float) $summary['grand_total'], self::FIGURE_TOLERANCE);

        foreach (['web-views.partials._order-summary', 'theme-views.partials._order-summery'] as $viewName) {
            app('request')->attributes->remove('cart_order_summary');
            $html = view($viewName)->render();

            $this->assertStringNotContainsString('Tax on shipping', $html, $viewName);
            $this->assertStringContainsString(webCurrencyConverter(amount: $summary['tax']), $html, $viewName);
            $this->assertStringContainsString(webCurrencyConverter(amount: $summary['grand_total']), $html, $viewName);
        }
    }

    public function test_the_order_summary_lists_the_coupon_after_the_subtotal_and_one_tax_row_in_both_themes(): void
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::RETAIL, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $this->orderWiseShippedCustomer(shippingCost: 25);
        $this->applyInHouseCoupon(discount: self::COUPON_DISCOUNT);
        session(['coupon_discount' => self::COUPON_DISCOUNT, 'coupon_type' => 'discount_on_purchase']);

        $rowOrders = [
            'web-views.partials._order-summary' => ['Subtotal', 'Coupon discount', 'Shipping', 'Discount on product', 'Tax', 'Total'],
            'theme-views.partials._order-summery' => ['Item price', 'Product discount', 'Subtotal', 'Coupon discount', 'Shipping', 'Tax', 'Total'],
        ];

        foreach ($rowOrders as $viewName => $labels) {
            app('request')->attributes->remove('cart_order_summary');
            $text = preg_replace('/\s+/', ' ', strip_tags(view($viewName)->render()));

            $this->assertStringNotContainsString('Tax on shipping', $text, $viewName);
            $this->assertLabelsAppearInOrder(text: $text, labels: $labels, viewName: $viewName);
        }
    }

    public function test_the_order_summary_tax_row_is_the_product_tax_without_a_delivery_charge(): void
    {
        $this->pinOrderWiseTaxWithDeliveryCharge(businessModule: BusinessModule::RETAIL, orderTaxRate: 15, deliveryChargeTaxRate: 8);
        $customer = $this->orderWiseShippedCustomer(shippingCost: 0);
        $summary = $this->cartService()->getCartSummary(customerId: $customer->id, sessionGuestId: null, requestGuestId: null);

        $this->assertEqualsWithDelta(0.0, (float) $summary['shipping_cost_tax'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) $summary['item_tax'], (float) $summary['tax'], self::FIGURE_TOLERANCE);

        foreach (['web-views.partials._order-summary', 'theme-views.partials._order-summery'] as $viewName) {
            app('request')->attributes->remove('cart_order_summary');
            $html = view($viewName)->render();

            $this->assertStringNotContainsString('Tax on shipping', $html, $viewName);
            $this->assertStringContainsString(webCurrencyConverter(amount: $summary['tax']), $html, $viewName);
        }
    }

    public function test_a_guest_summary_drops_the_order_wise_method_once_the_shipping_type_is_category_wise(): void
    {
        $guestId = (string) random_int(900000, 999999);
        $this->withSession(['guest_id' => $guestId]);
        session(['guest_id' => $guestId]);
        $this->setBusinessSetting(type: 'shipping_method', value: 'inhouse_shipping');
        $this->setBusinessSetting(type: 'free_delivery_status', value: 0);
        $row = $this->addInHouseRow(customer: null, staleOffset: 0, guestId: $guestId);
        CartShipping::query()->create(['cart_group_id' => $row->cart_group_id, 'shipping_method_id' => 1, 'shipping_cost' => 10]);
        $this->useShippingType(sellerId: CartService::ADMIN_SHIPPING_SELLER_ID, shippingType: ShippingTypeService::TYPE_CATEGORY_WISE);

        $summary = $this->cartService()->getCartSummary(customerId: null, sessionGuestId: $guestId, requestGuestId: null);
        $categoryWiseCost = app(ShippingTypeService::class)->resolveProductShippingCost(product: $row->product()->first(), quantity: $row->quantity);

        $this->assertEqualsWithDelta($categoryWiseCost, (float) $summary['shipping_cost'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($categoryWiseCost, (float) $summary['items']->firstWhere('id', $row->id)->shipping_cost, self::FIGURE_TOLERANCE);
    }

    public function test_opening_the_cart_unticks_a_line_whose_stock_ran_out(): void
    {
        $customer = $this->customer();
        $outOfStockRow = $this->addInHouseRow(customer: $customer, staleOffset: 0);
        Product::query()->whereKey($outOfStockRow->product_id)->update(['current_stock' => 0]);
        $inStockProduct = $this->otherInStockProduct(excludedId: $outOfStockRow->product_id);
        $inStockRow = $this->createCartRow(
            product: $inStockProduct,
            customer: $customer,
            guestId: null,
            cartGroupId: $outOfStockRow->cart_group_id,
            price: (float) $inStockProduct->unit_price,
            sellerId: CartService::IN_HOUSE_CART_SELLER_ID,
            sellerIs: 'admin',
        );

        $this->actingAs($customer, 'customer');
        $this->cartService()->uncheckOutOfStockItems(customerId: $customer->id, guestId: null);

        $this->assertSame(0, (int) $outOfStockRow->fresh()->is_checked);
        $this->assertSame(1, (int) $inStockRow->fresh()->is_checked);

        app('request')->attributes->remove('cart_order_summary');
        $view = view('theme-views.partials._order-summery');
        app('view')->callComposer($view);
        $checkedItems = $view->getData()['cartSummary']['checked_items'];

        $this->assertFalse($checkedItems->contains('id', $outOfStockRow->id));
        $this->assertTrue($checkedItems->contains('id', $inStockRow->id));
    }

    public function test_ticking_an_out_of_stock_line_again_does_not_put_it_back_in_the_order(): void
    {
        $customer = $this->customer();
        $outOfStockRow = $this->addInHouseRow(customer: $customer, staleOffset: 0);
        Product::query()->whereKey($outOfStockRow->product_id)->update(['current_stock' => 0]);

        $this->cartService()->updateCheckedItems(ownerId: $customer->id, isGuest: CartService::CUSTOMER, ids: [$outOfStockRow->id]);
        $this->cartService()->refreshOwnerCart(customerId: $customer->id, sessionGuestId: null, requestGuestId: null);

        $this->assertSame(0, (int) $outOfStockRow->fresh()->is_checked);
    }

    public function test_the_v6_cart_list_unticks_a_line_whose_stock_ran_out(): void
    {
        Passport::$validateKeyPermissions = false;
        $customer = $this->customer();
        $outOfStockRow = $this->addInHouseRow(customer: $customer, staleOffset: 0);
        Product::query()->whereKey($outOfStockRow->product_id)->update(['current_stock' => 0]);

        try {
            $this->getJson('/api/v6/customer/cart', ['lang' => 'en', ...$this->actingAsCustomer($customer)])->assertOk();
        } finally {
            Passport::$validateKeyPermissions = true;
        }

        $this->assertSame(0, (int) $outOfStockRow->fresh()->is_checked);
    }

    public function test_the_header_saved_figure_drops_a_coupon_turned_off_after_it_was_applied(): void
    {
        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->actingAs($customer, 'customer');
        $this->applyInHouseCoupon(discount: self::COUPON_DISCOUNT);
        session(['coupon_discount' => self::COUPON_DISCOUNT, 'coupon_type' => 'discount_on_purchase']);

        $savedWithCoupon = (float) $this->composeHeaderCartSummary()['total_saved'];
        Coupon::query()->where('code', self::COUPON_CODE)->update(['status' => 0]);
        $savedWithoutCoupon = (float) $this->composeHeaderCartSummary()['total_saved'];

        $this->assertEqualsWithDelta(self::COUPON_DISCOUNT, $savedWithCoupon - $savedWithoutCoupon, self::FIGURE_TOLERANCE);
    }

    public function test_the_header_saved_figure_ignores_a_stale_coupon_discount_left_in_the_session(): void
    {
        $customer = $this->customer();
        $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $this->actingAs($customer, 'customer');

        $savedWithoutSessionCoupon = (float) $this->composeHeaderCartSummary()['total_saved'];
        session(['coupon_code' => 'NO-SUCH-COUPON', 'coupon_discount' => 50, 'coupon_type' => 'discount_on_purchase']);

        $this->assertEqualsWithDelta($savedWithoutSessionCoupon, (float) $this->composeHeaderCartSummary()['total_saved'], self::FIGURE_TOLERANCE);
    }

    public function test_the_product_page_price_is_capped_at_the_stock_left(): void
    {
        $product = $this->retailProduct();
        Product::query()->whereKey($product->id)->update(['current_stock' => 5, 'minimum_order_qty' => 1]);
        $guestId = (string) random_int(900000, 999999);

        $response = $this->withSession(['guest_id' => $guestId])->post(route('cart.variant-price'), [
            'id' => $product->id,
            'quantity' => 70,
        ]);

        $response->assertOk();
        $this->assertSame(5, (int) $response->json('in_cart_quantity'));
        $this->assertSame(
            webCurrencyConverter((float) $product->unit_price - getProductPriceByType(product: Product::query()->find($product->id), type: 'discounted_amount', result: 'value', price: $product->unit_price)),
            $response->json('unit_price'),
        );
    }

    public function test_placement_refresh_still_persists_repriced_tax(): void
    {
        $customer = $this->customer();
        $row = $this->addInHouseRow(customer: $customer, staleOffset: 0);
        $row->forceFill(['tax' => 987654])->save();

        $this->cartService()->getOrderGenerateCartList(
            customerId: $customer->id,
            sessionGuestId: null,
            requestGuestId: null,
            groupCouponDiscounts: [],
            groupReferralDiscounts: [],
            shippingAddressId: 0,
            billingAddressId: 0,
        );

        $this->assertNotEqualsWithDelta(987654, (float) $row->fresh()->tax, self::FIGURE_TOLERANCE);
    }

    public function test_without_persisting_refresh_restores_the_persisting_mode(): void
    {
        $customer = $this->customer();
        $row = $this->addInHouseRow(customer: $customer, staleOffset: 50);
        $storedPrice = (float) $row->fresh()->price;
        $service = $this->cartService();

        $service->withoutPersistingRefresh(fn () => $service->refreshPrices(customerId: $customer->id, guestId: null));

        $this->assertEqualsWithDelta($storedPrice, (float) $row->fresh()->price, self::FIGURE_TOLERANCE);

        $service->refreshPrices(customerId: $customer->id, guestId: null);

        $this->assertNotEqualsWithDelta($storedPrice, (float) $row->fresh()->price, self::FIGURE_TOLERANCE);
    }

    private function isFreshProcess(): bool
    {
        return getenv(self::FRESH_PROCESS_FLAG) === '1';
    }

    private function assertFreshProcessPasses(string $testMethod): void
    {
        $process = new Process(
            command: [PHP_BINARY, base_path('vendor/bin/phpunit'), '--filter', '/'.preg_quote(static::class.'::'.$testMethod, '/').'$/', (new ReflectionClass(static::class))->getFileName()],
            cwd: base_path(),
            env: [self::FRESH_PROCESS_FLAG => '1'],
            timeout: 300,
        );
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(0, $process->getExitCode(), $output);

        if (str_contains($output, 'skipped')) {
            $this->markTestSkipped('Fresh-process run skipped: '.trim(Str::afterLast($output, 'Test database has no')));
        }
    }

    private function restoreEnvironmentValue(array &$bucket, string $key, mixed $value): void
    {
        if ($value === null) {
            unset($bucket[$key]);

            return;
        }

        $bucket[$key] = $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function assertSummaryMatchesLegacy(?User $customer, ?string $guestId, float $couponDiscount = 0, bool $withReferral = false): array
    {
        if ($customer !== null) {
            $this->actingAs($customer, 'customer');
        }

        $groupCouponDiscounts = [];
        $groupReferralDiscounts = [];
        $baseline = $this->cartService()->getCartSummary(customerId: $customer?->id, sessionGuestId: $guestId, requestGuestId: null);

        if ($couponDiscount > 0) {
            $this->applyInHouseCoupon(discount: $couponDiscount);
            $inHouseGroupId = collect($baseline['groups'])->search(fn (array $group): bool => $group['seller_is'] === CartService::SELLER_IS_ADMIN);
            $groupCouponDiscounts[$inHouseGroupId] = [
                'discount' => $couponDiscount,
                'coupon_bearer' => CartService::SELLER_IS_ADMIN,
                'coupon_code' => self::COUPON_CODE,
                'coupon_type' => null,
            ];
        }

        if ($withReferral) {
            $groupReferralDiscounts = $this->referralDiscountsFor(customer: $customer, baseline: $baseline, couponDiscount: $couponDiscount, groupCouponDiscounts: $groupCouponDiscounts);
        }

        $summary = $this->cartService()->getCartSummary(
            customerId: $customer?->id,
            sessionGuestId: $guestId,
            requestGuestId: null,
            groupCouponDiscounts: $groupCouponDiscounts,
            groupReferralDiscounts: $groupReferralDiscounts,
            couponDiscount: $couponDiscount,
        );

        CartManager::resetCartRequestCache();
        $checkedItems = CartManager::getCartListQuery(type: 'checked');
        $legacyTax = CartManager::getCartListTaxAmount();

        $this->assertEqualsWithDelta($checkedItems->sum(fn (Model $item): float => $item['price'] * $item['quantity']), (float) $summary['subtotal'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($checkedItems->sum(fn (Model $item): float => $item['discount'] * $item['quantity']), (float) $summary['discount_on_product'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($legacyTax['item_tax'], (float) $summary['item_tax'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($legacyTax['shipping_cost_tax'], (float) $summary['shipping_cost_tax'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) CartManager::get_shipping_cost(type: 'checked'), (float) $summary['shipping_cost'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta((float) CartManager::getShippingCostSavedForFreeDelivery(type: 'checked'), (float) $summary['shipping_cost_saved'], self::FIGURE_TOLERANCE);

        $this->assertTotalsMatchLegacy(summary: $summary, customer: $customer, couponDiscount: $couponDiscount);

        foreach ($summary['groups'] as $groupId => $group) {
            $legacyMinimumOrder = OrderManager::verifyCartListMinimumOrderAmount(request(), $groupId);
            $legacyFreeDelivery = OrderManager::getFreeDeliveryOrderAmountArray($groupId);

            $this->assertSame($legacyMinimumOrder['status'], $group['minimum_order']['status']);
            $this->assertEqualsWithDelta((float) $legacyMinimumOrder['minimum_order_amount'], (float) $group['minimum_order']['minimum_order_amount'], self::FIGURE_TOLERANCE);
            $this->assertEqualsWithDelta((float) $legacyMinimumOrder['amount'], (float) $group['minimum_order']['amount'], self::FIGURE_TOLERANCE);
            $this->assertEqualsWithDelta((float) $legacyFreeDelivery['amount'], (float) $group['free_delivery']['amount'], self::FIGURE_TOLERANCE);
            $this->assertEquals($legacyFreeDelivery['status'], $group['free_delivery']['status']);
            $this->assertEquals($legacyFreeDelivery['percentage'], $group['free_delivery']['percentage']);
            $this->assertEqualsWithDelta((float) $legacyFreeDelivery['amount_need'], (float) $group['free_delivery']['amount_need'], self::FIGURE_TOLERANCE);
            $this->assertEqualsWithDelta((float) $legacyFreeDelivery['shipping_cost_saved'], (float) $group['free_delivery']['shipping_cost_saved'], self::FIGURE_TOLERANCE);
        }

        foreach ($summary['items'] as $item) {
            $legacyItem = Cart::query()->with(['product', 'allProducts.seller.shop'])->find($item->id);

            $this->assertSame(CartManager::getCartItemCurrentStock($legacyItem), $summary['current_stocks'][$item->id]);
            $this->assertSame(CartManager::isCartItemPurchasable($legacyItem), $summary['purchasable_items'][$item->id]);
        }

        return $summary;
    }

    private function assertTotalsMatchLegacy(array $summary, ?User $customer, float $couponDiscount): void
    {
        CartManager::resetCartRequestCache();
        $checkedItems = CartManager::getCartListQuery(type: 'checked');
        $legacyTax = CartManager::getCartListTaxAmount();
        $legacyShipping = (float) CartManager::get_shipping_cost(type: 'checked');
        $legacyShippingSaved = (float) CartManager::getShippingCostSavedForFreeDelivery(type: 'checked');
        $legacyShippingPayable = $checkedItems->isEmpty() ? 0 : $legacyShipping - $legacyShippingSaved;
        $legacySubtotal = $checkedItems->sum(fn (Model $item): float => $item['price'] * $item['quantity']);
        $legacyDiscount = $checkedItems->sum(fn (Model $item): float => $item['discount'] * $item['quantity']);
        $legacyReferral = $customer === null ? 0 : (float) CustomerManager::getReferralDiscountAmount(user: $customer, couponDiscount: $couponDiscount);
        $legacyGrandTotal = $legacySubtotal + $legacyTax['item_tax'] + $legacyTax['shipping_cost_tax'] + $legacyShippingPayable - $couponDiscount - $legacyDiscount - $legacyReferral;

        $this->assertEqualsWithDelta($legacyShippingPayable, (float) $summary['shipping_cost_payable'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($couponDiscount, (float) $summary['coupon_discount'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($legacyReferral, (float) $summary['referral_discount'], self::FIGURE_TOLERANCE);
        $this->assertEqualsWithDelta($legacyGrandTotal, (float) $summary['grand_total'], self::FIGURE_TOLERANCE);
    }

    private function referralDiscountsFor(User $customer, array $baseline, float $couponDiscount, array $groupCouponDiscounts): array
    {
        $referralService = app(ReferralCustomerService::class);
        $referralCustomer = $referralService->findRedeemableForCustomer(customerId: $customer->id, completedOrderCount: 0);
        $bases = $this->cartService()->getReferralDiscountBases(cartItems: $baseline['checked_items'], totalCouponDiscount: $couponDiscount, groupCouponDiscounts: $groupCouponDiscounts);
        $discounts = [];

        foreach ($bases['group_amounts'] as $cartGroupId => $groupAmount) {
            $discounts[$cartGroupId] = $referralService->calculateReferralDiscount(referralCustomer: $referralCustomer, totalAmount: $bases['total_amount'], groupAmount: $groupAmount);
        }

        return $discounts;
    }

    private function applyInHouseCoupon(float $discount): void
    {
        Coupon::query()->where('code', self::COUPON_CODE)->delete();
        Coupon::query()->create([
            'added_by' => 'admin',
            'business_module' => BusinessModule::RETAIL,
            'coupon_type' => 'discount_on_purchase',
            'coupon_bearer' => 'inhouse',
            'seller_id' => null,
            'customer_id' => 0,
            'title' => 'Cart summary coupon',
            'code' => self::COUPON_CODE,
            'start_date' => now()->subDay()->toDateString(),
            'expire_date' => now()->addDay()->toDateString(),
            'min_purchase' => 0,
            'max_discount' => $discount,
            'discount' => $discount,
            'discount_type' => 'amount',
            'status' => 1,
            'limit' => 100,
        ]);

        session()->put('coupon_code', self::COUPON_CODE);
    }

    private function seedReferralDiscount(User $customer): void
    {
        ReferralCustomer::query()->create([
            'user_id' => $customer->id,
            'refer_by' => $customer->id,
            'ref_by_earning_amount' => 0,
            'customer_discount_amount' => self::REFERRAL_PERCENTAGE,
            'customer_discount_amount_type' => 'percentage',
            'customer_discount_validity' => 30,
            'customer_discount_validity_type' => 'day',
            'is_used' => 0,
            'is_used_by_refer' => 0,
            'is_checked' => 0,
        ]);
    }

    private function listenForCartWrites(): void
    {
        DB::listen(function ($query): void {
            if (preg_match('/^\s*(update|delete)\s+(from\s+)?`?(carts|cart_shippings)`?/i', $query->sql)) {
                $this->cartWrites[] = $query->sql;
            }
        });
    }

    private function composeHeaderCartSummary(): array
    {
        app('request')->attributes->remove('cart_header_summary');
        $view = view('layouts.front-end.partials._cart');
        app('view')->callComposer($view);

        return $view->getData()['headerCartSummary'];
    }

    private function cartService(): CartService
    {
        return app(CartService::class);
    }

    private function enableFreeDelivery(string $responsibility): void
    {
        $this->setBusinessSetting(type: 'free_delivery_status', value: 1);
        $this->setBusinessSetting(type: 'free_delivery_responsibility', value: $responsibility);
        $this->setBusinessSetting(type: 'inhouse_free_delivery_status', value: 1);
        $this->setBusinessSetting(type: 'free_delivery_over_amount', value: 1000);
        $this->setBusinessSetting(type: 'free_delivery_over_amount_seller', value: 1);
    }

    private function setBusinessSetting(string $type, mixed $value): void
    {
        $setting = BusinessSetting::query()->updateOrCreate(['type' => $type], ['value' => $value]);

        getWebConfig(name: 'company_name');

        $collection = RequestMemo::remember(key: 'web-config:table', resolver: fn () => app(BusinessSettingService::class)->getCachedList());
        $existing = $collection?->firstWhere('type', $type);

        if ($existing) {
            $existing->value = $value;
        } else {
            $collection?->push($setting);
        }
    }

    private function orderWiseShippedCustomer(float $shippingCost): User
    {
        $this->setBusinessSetting(type: 'shipping_method', value: 'inhouse_shipping');
        $this->setBusinessSetting(type: 'free_delivery_status', value: 0);
        $this->useShippingType(sellerId: CartService::ADMIN_SHIPPING_SELLER_ID, shippingType: ShippingTypeService::TYPE_ORDER_WISE);
        $customer = $this->customer();
        $row = $this->addInHouseRow(customer: $customer, staleOffset: 0);
        CartShipping::query()->create(['cart_group_id' => $row->cart_group_id, 'shipping_method_id' => 1, 'shipping_cost' => $shippingCost]);
        $this->actingAs($customer, 'customer');
        session(['local' => 'en']);

        return $customer;
    }

    private function useShippingType(int $sellerId, string $shippingType): void
    {
        ShippingType::query()->where(['seller_id' => $sellerId, 'context' => BusinessModule::RETAIL])->delete();
        ShippingType::query()->create(['seller_id' => $sellerId, 'context' => BusinessModule::RETAIL, 'shipping_type' => $shippingType]);
    }

    private function addInHouseRow(?User $customer, float $staleOffset, ?string $guestId = null): Cart
    {
        $product = $this->retailProduct();

        return $this->createCartRow(
            product: $product,
            customer: $customer,
            guestId: $guestId,
            cartGroupId: ($customer?->id ?? $guestId).'-'.Str::random(5).'-inhouse',
            price: (float) $product->unit_price + $staleOffset,
            sellerId: CartService::IN_HOUSE_CART_SELLER_ID,
            sellerIs: 'admin',
        );
    }

    private function addVendorRow(User $customer, Model $product, Seller $seller, float $staleOffset): Cart
    {
        return $this->createCartRow(
            product: $product,
            customer: $customer,
            guestId: null,
            cartGroupId: $customer->id.'-'.Str::random(5).'-vendor',
            price: (float) $product->unit_price + $staleOffset,
            sellerId: (int) $seller->id,
            sellerIs: 'seller',
        );
    }

    private function createCartRow(Model $product, ?User $customer, ?string $guestId, string $cartGroupId, float $price, int $sellerId, string $sellerIs): Cart
    {
        return Cart::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer?->id ?? $guestId,
            'is_guest' => $customer === null ? CartService::GUEST : CartService::CUSTOMER,
            'cart_group_id' => $cartGroupId,
            'product_id' => $product->id,
            'product_type' => CartService::PRODUCT_TYPE_PHYSICAL,
            'variant' => '',
            'variations' => json_encode([]),
            'choices' => json_encode([]),
            'quantity' => max(1, (int) $product->minimum_order_qty),
            'price' => $price,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'is_checked' => 1,
            'slug' => $product->slug,
            'name' => $product->name,
            'thumbnail' => $product->thumbnail,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'shipping_cost' => 0,
            'shipping_type' => ShippingTypeService::TYPE_ORDER_WISE,
        ]);
    }

    /**
     * @return array{0: Seller, 1: Model}
     */
    private function sellerRetailProduct(): array
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->whereHas('shop')->whereHas('product', fn (Builder $query) => $query
                ->where('business_module', BusinessModule::RETAIL)
                ->where(['product_type' => CartService::PRODUCT_TYPE_PHYSICAL, 'added_by' => 'seller']))->first(),
            'approved seller with a shop and an active retail physical product',
        );
        $product = Product::query()
            ->where('business_module', BusinessModule::RETAIL)
            ->where(['product_type' => CartService::PRODUCT_TYPE_PHYSICAL, 'added_by' => 'seller', 'user_id' => $seller->id])
            ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
            ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
            ->where('unit_price', '>', 0)
            ->with('seller.shop')
            ->first();

        $product = $this->requireFixture($product, 'retail physical vendor product without variations');

        return [$seller, $this->makeStorefrontVisible(product: $product)];
    }

    private function otherInStockProduct(int $excludedId): Model
    {
        $product = $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
                ->where('added_by', 'admin')
                ->whereKeyNot($excludedId)
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->first(),
            'a second in-house retail physical product without variations',
        );

        Product::query()->whereKey($product->id)->update(['current_stock' => 100, 'minimum_order_qty' => 1]);

        return $this->makeStorefrontVisible(product: $product);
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

        return $this->makeStorefrontVisible(product: $product);
    }

    private function makeStorefrontVisible(Model $product): Model
    {
        Product::query()->whereKey($product->id)->update(['status' => 1, 'request_status' => 1, 'brand_id' => null]);

        return Product::query()->with('seller.shop')->findOrFail($product->id);
    }

    private function customer(): User
    {
        $customer = User::query()->create([
            'name' => 'Cart Summary',
            'f_name' => 'Cart',
            'l_name' => 'Summary',
            'email' => 'cart-summary-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);

        return $customer;
    }
}
