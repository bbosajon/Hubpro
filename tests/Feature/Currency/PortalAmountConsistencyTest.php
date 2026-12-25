<?php

namespace Tests\Feature\Currency;

use App\Enums\BusinessModule;
use App\Http\Controllers\Admin\Order\OrderController as AdminOrderController;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class PortalAmountConsistencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use PinsCurrencies;

    private const IN_HOUSE_SELLER_ID = 1;

    private const SEAT_PROTECTOR_PRICE = 25;

    private const SEAT_PROTECTOR_DISCOUNT = 1.25;

    private const CRATE_ENGINE_PRICE = 2500;

    private const COUPON_DISCOUNT = 252.375;

    private const TAX_AFTER_COUPON = 181.71;

    private const ORDER_AMOUNT = 2453.085;

    private const THEMES = ['default', 'theme_aster'];

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/portal-amount-consistency-views';

    private const STUB_LAYOUTS = ['layouts/admin/app', 'layouts/vendor/app'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        RequestMemo::flush();
        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            if (is_file(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php')) {
                unlink(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php');
            }
        }

        $this->restoreLanguageFiles();
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public static function decimalPlaces(): array
    {
        return [
            'two decimals' => [2],
            'three decimals' => [3],
            'no decimals' => [0],
        ];
    }

    #[DataProvider('decimalPlaces')]
    public function test_the_admin_order_details_and_invoice_show_the_coupon_and_total_rounded_half_up(int $decimals): void
    {
        $this->pinSingleUsdCurrency(decimals: $decimals);
        $order = $this->bidEightOrder(sellerIs: 'admin', sellerId: self::IN_HOUSE_SELLER_ID);
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
        $this->stubPanelLayouts();

        $details = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->getContent();

        $this->assertShowsBidEightFigures(html: $details, decimals: $decimals, portal: 'admin order details');
        $this->assertShowsBidEightFigures(html: $this->renderAdminInvoice(order: $order), decimals: $decimals, portal: 'admin invoice');
    }

    #[DataProvider('decimalPlaces')]
    public function test_the_vendor_order_details_and_invoice_show_the_coupon_and_total_rounded_half_up(int $decimals): void
    {
        $this->pinSingleUsdCurrency(decimals: $decimals);
        $seller = $this->approvedSeller();
        $order = $this->bidEightOrder(sellerIs: 'seller', sellerId: (int) $seller->id);
        $this->stubPanelLayouts();

        $details = $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.retail.orders.details', ['id' => $order->id]))
            ->assertOk()
            ->getContent();

        $this->assertShowsBidEightFigures(html: $details, decimals: $decimals, portal: 'vendor order details');
        $this->assertShowsBidEightFigures(html: $this->renderVendorInvoice(order: $order), decimals: $decimals, portal: 'vendor invoice');
    }

    #[DataProvider('decimalPlaces')]
    public function test_the_customer_order_details_and_invoice_show_the_same_figures_on_every_theme(int $decimals): void
    {
        $this->pinSingleUsdCurrency(decimals: $decimals);
        $this->bootStorefrontTheme();
        $order = $this->bidEightOrder(sellerIs: 'admin', sellerId: self::IN_HOUSE_SELLER_ID);
        $customer = User::query()->findOrFail($order->customer_id);

        $response = $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('account-order-details', ['id' => $order->id]))
            ->assertOk();

        $this->assertShowsBidEightFigures(html: $response->getContent(), decimals: $decimals, portal: 'customer order details');

        foreach (self::THEMES as $theme) {
            $themeViewNames = $this->useTheme(theme: $theme);

            $this->assertShowsBidEightFigures(
                html: view($themeViewNames['account_order_details'], $response->original->getData())->render(),
                decimals: $decimals,
                portal: "customer order details ({$theme})",
            );
            $this->assertShowsBidEightFigures(
                html: view($themeViewNames['order_invoice'], [
                    'order' => Order::query()->with(['seller', 'shipping', 'details'])->findOrFail($order->id),
                    'invoiceSettings' => getWebConfig(name: 'invoice_settings'),
                    'direction' => 'ltr',
                ])->render(),
                decimals: $decimals,
                portal: "customer invoice ({$theme})",
            );
        }
    }

    public function test_the_v6_customer_and_vendor_order_apis_return_the_stored_figures_unrounded(): void
    {
        $this->pinSingleUsdCurrency(decimals: 2);
        $seller = $this->approvedSeller();
        $order = $this->bidEightOrder(sellerIs: 'seller', sellerId: (int) $seller->id);
        $customer = User::query()->findOrFail($order->customer_id);

        $customerOrder = $this->getJson('api/v6/customer/orders/'.$order->id, ['lang' => 'en', ...$this->actingAsCustomer($customer)])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');

        $this->assertEqualsWithDelta(self::COUPON_DISCOUNT, (float) $customerOrder['discount_amount'], 0.0000001);
        $this->assertEqualsWithDelta(self::ORDER_AMOUNT, (float) $customerOrder['order_amount'], 0.0000001);
        $this->assertEqualsWithDelta(self::TAX_AFTER_COUPON, (float) $customerOrder['total_tax_amount'], 0.0000001);
        $this->assertSame('252.38', number_format(round((float) $customerOrder['discount_amount'], 2), 2));
        $this->assertSame('2,453.09', number_format(round((float) $customerOrder['order_amount'], 2), 2));

        $vendorOrder = $this->getJson('api/v6/seller/orders/'.$order->id, ['lang' => 'en', ...$this->sellerHeaders($seller)])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->json('content.data');

        $vendorOrderRow = $vendorOrder[0]['order'] ?? $vendorOrder['order'] ?? null;
        $this->assertIsArray($vendorOrderRow, 'The v6 vendor order details carry the order row.');
        $this->assertEqualsWithDelta(self::COUPON_DISCOUNT, (float) $vendorOrderRow['discount_amount'], 0.0000001);
        $this->assertEqualsWithDelta(self::ORDER_AMOUNT, (float) $vendorOrderRow['order_amount'], 0.0000001);
        $this->assertEqualsWithDelta(self::TAX_AFTER_COUPON, (float) $vendorOrderRow['total_tax_amount'], 0.0000001);
    }

    public function test_the_panel_helper_rounds_half_up_like_the_storefront_helper(): void
    {
        foreach ([0, 2, 3] as $decimals) {
            $this->pinSingleUsdCurrency(decimals: $decimals);

            foreach ([self::COUPON_DISCOUNT, self::ORDER_AMOUNT, self::TAX_AFTER_COUPON, 1.4378, 11.0978, 1.005] as $storedAmount) {
                $this->assertSame(
                    webCurrencyConverterOnlyDigit(amount: $storedAmount),
                    usdToDefaultCurrency(amount: $storedAmount),
                    "{$storedAmount} at {$decimals} decimals reads the same in the panel and on the storefront.",
                );
                $this->assertSame(
                    setCurrencySymbol(amount: usdToDefaultCurrency(amount: $storedAmount), currencyCode: getCurrencyCode()),
                    webCurrencyConverter(amount: $storedAmount),
                );
            }
        }

        $this->pinSingleUsdCurrency(decimals: 2);
        $this->assertSame(252.38, usdToDefaultCurrency(amount: self::COUPON_DISCOUNT));
        $this->assertSame(2453.09, usdToDefaultCurrency(amount: self::ORDER_AMOUNT));
        $this->assertSame(252.37, usdToDefaultCurrencyRoundedDown(amount: self::COUPON_DISCOUNT));
        $this->assertSame(2453.08, usdToDefaultCurrencyRoundedDown(amount: self::ORDER_AMOUNT));
    }

    private function assertShowsBidEightFigures(string $html, int $decimals, string $portal): void
    {
        foreach (['coupon' => self::COUPON_DISCOUNT, 'total' => self::ORDER_AMOUNT, 'tax' => self::TAX_AFTER_COUPON] as $figure => $storedAmount) {
            $halfUp = number_format(round($storedAmount, $decimals), $decimals);
            $roundedDown = number_format(floor(round($storedAmount * (10 ** $decimals), 6)) / (10 ** $decimals), $decimals);

            $this->assertMatchesRegularExpression($this->standaloneAmountPattern(amount: $halfUp), $html, "The {$portal} shows the {$figure} as {$halfUp}.");

            if ($roundedDown !== $halfUp) {
                $this->assertDoesNotMatchRegularExpression($this->standaloneAmountPattern(amount: $roundedDown), $html, "The {$portal} must not show the {$figure} rounded down to {$roundedDown}.");
            }
        }
    }

    private function standaloneAmountPattern(string $amount): string
    {
        return '/(?<![\\d.,])'.preg_quote($amount, '/').'(?![.,]?\\d)/';
    }

    private function bidEightOrder(string $sellerIs, int $sellerId): Order
    {
        $template = $this->requireFixture(
            Order::query()->where('business_module', BusinessModule::RETAIL)->where('order_type', 'default_type')->whereHas('details')->whereNotNull('customer_id')->where('is_guest', 0)->orderBy('id')->first(),
            'retail customer order with details',
        );
        $templateLine = $template->details()->orderBy('id')->firstOrFail();

        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'order_group_id' => 'portal-amounts-'.Str::lower(Str::random(16)),
            'seller_is' => $sellerIs,
            'seller_id' => $sellerId,
            'order_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::ORDER_AMOUNT,
            'init_order_amount' => self::ORDER_AMOUNT,
            'paid_amount' => 0,
            'discount_amount' => self::COUPON_DISCOUNT,
            'discount_type' => 'coupon_discount',
            'coupon_code' => 'seller',
            'coupon_discount_bearer' => 'inhouse',
            'total_tax_amount' => self::TAX_AFTER_COUPON,
            'tax_model' => 'exclude',
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'free_delivery_bearer' => null,
            'extra_discount' => 0,
            'extra_discount_type' => null,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'edited_status' => 0,
            'delivery_man_id' => null,
            'deliveryman_charge' => 0,
            'is_pause' => 0,
            'created_at' => now(),
        ])->save();

        $this->addLine(order: $order, template: $templateLine, name: 'Waterproof Seat Protector', price: self::SEAT_PROTECTOR_PRICE, discount: self::SEAT_PROTECTOR_DISCOUNT);
        $this->addLine(order: $order, template: $templateLine, name: 'HP Boss Crate Engine', price: self::CRATE_ENGINE_PRICE, discount: 0);

        return $order->fresh();
    }

    private function addLine(Order $order, OrderDetail $template, string $name, float $price, float $discount): void
    {
        $productDetails = json_decode((string) $template->getRawOriginal('product_details'), true) ?: [];

        $line = $template->replicate();
        $line->forceFill([
            'order_id' => $order->id,
            'seller_id' => $order->seller_id,
            'product_details' => json_encode([...$productDetails, 'name' => $name]),
            'qty' => 1,
            'price' => $price,
            'discount' => $discount,
            'tax' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => OrderService::STATUS_PENDING,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'refund_request' => 0,
        ])->save();
    }

    private function renderAdminInvoice(Order $order): string
    {
        $controller = app(AdminOrderController::class);
        $order = Order::query()->with(['details.product', 'customer', 'shipping', 'seller.shop', 'latestEditHistory'])->findOrFail($order->id);

        return view('admin-views.order.invoice', (new ReflectionMethod($controller, 'getInvoiceViewData'))->invoke($controller, $order))->render();
    }

    private function renderVendorInvoice(Order $order): string
    {
        $order = Order::query()->with(['details.product', 'customer', 'shipping', 'seller', 'latestEditHistory'])->findOrFail($order->id);

        return view('vendor-views.order.invoice', [
            ...app(OrderService::class)->getSellerInvoiceViewData(order: $order),
            'direction' => 'ltr',
            'lang' => 'en',
        ])->render();
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
    }

    private function pinSingleUsdCurrency(int $decimals): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency', decimals: $decimals);
        $this->pinBusinessSetting(type: 'currency_symbol_position', value: 'left');
        $this->forgetCurrencyState();
    }

    private function bootStorefrontTheme(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.config('app.theme').'/file_names.php'));
        }

        $this->app['view']->addLocation(base_path('resources/themes/'.config('app.theme')));

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function useTheme(string $theme): array
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);
        $this->app['view']->addLocation($themePath);

        return include $themePath.'/file_names.php';
    }

    private function stubPanelLayouts(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            $path = self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php';

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, "@yield('content')@stack('script')");
        }

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}
