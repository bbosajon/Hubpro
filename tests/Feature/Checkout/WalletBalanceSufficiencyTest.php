<?php

namespace Tests\Feature\Checkout;

use App\Enums\BusinessModule;
use App\Events\CheckoutOrdersPlacingEvent;
use App\Events\OrderPlacedEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\New\CartService;
use App\Services\New\CustomerService;
use App\Services\New\OrderService;
use App\Utils\Convert;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Laravel\Passport\Passport;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class WalletBalanceSufficiencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const ORDER_SUBTOTAL = 1000;

    private const ONE_CENT = 0.01;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Passport::$validateKeyPermissions = false;
        $this->rememberLanguageFiles();
        Event::fake([OrderPlacedEvent::class]);
        $this->pinSellerwiseShipping();
        $this->pinBusinessSettings(settings: ['wallet_status' => 1, 'delivery_country_restriction' => 0, 'delivery_zip_code_area_restriction' => 0]);
        $this->bootActiveTheme();
        $this->bootStorefrontViewData();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;
        $this->restoreLanguageFiles();

        RequestMemo::flush();

        parent::tearDown();
    }

    public function test_a_balance_equal_to_the_total_enables_the_button_and_places_the_order(): void
    {
        $customer = $this->customerWithRetailCart();
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);

        $this->assertSame((float) Convert::default($payableAmount), $payableAmount, 'This check needs the default currency at the USD rate.');

        $customer->forceFill(['wallet_balance' => $payableAmount])->save();

        $page = $this->paymentPage(customer: $customer);
        $this->assertTrue($page->viewData('isWalletBalanceSufficient'));

        $this->actingAs($customer, 'customer')
            ->withSession($this->checkoutSession(customer: $customer))
            ->post(route('checkout-complete-wallet'), ['payment_method' => OrderService::PAYMENT_METHOD_WALLET])
            ->assertRedirect();

        $order = $this->placedOrders(customer: $customer)->first();

        $this->assertNotNull($order);
        $this->assertSame(OrderService::PAYMENT_METHOD_WALLET, $order->payment_method);
        $this->assertSame(0.0, round((float) $customer->fresh()->wallet_balance, 2));
    }

    public function test_a_balance_one_cent_short_disables_the_button_and_places_nothing(): void
    {
        $customer = $this->customerWithRetailCart();
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);
        $shortBalance = round($payableAmount - self::ONE_CENT, 2);

        $customer->forceFill(['wallet_balance' => $shortBalance])->save();
        $walletTransactionsBefore = WalletTransaction::query()->where('user_id', $customer->id)->count();

        $page = $this->paymentPage(customer: $customer);
        $this->assertFalse($page->viewData('isWalletBalanceSufficient'));

        $this->actingAs($customer, 'customer')
            ->withSession($this->checkoutSession(customer: $customer))
            ->post(route('checkout-complete-wallet'), ['payment_method' => OrderService::PAYMENT_METHOD_WALLET])
            ->assertRedirect();

        $this->assertCount(0, $this->placedOrders(customer: $customer));
        $this->assertSame($shortBalance, round((float) $customer->fresh()->wallet_balance, 2));
        $this->assertSame($walletTransactionsBefore, WalletTransaction::query()->where('user_id', $customer->id)->count());
        $this->assertContains('warning', collect(session(ToastMagic::SESSION_KEY, []))->pluck('type')->all());
    }

    public function test_the_guarded_debit_alone_rolls_back_orders_transactions_and_the_cart_when_every_check_is_bypassed(): void
    {
        $customer = $this->customerWithRetailCart();
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);
        $shortBalance = round($payableAmount - self::ONE_CENT, 2);
        $customer->forceFill(['wallet_balance' => $shortBalance])->save();
        $this->bypassWalletSufficiencyChecks();
        $cartRowsBefore = Cart::query()->where('customer_id', $customer->id)->count();
        $journalsBefore = DB::table('ledger_journals')->count();
        $orderTransactionsBefore = DB::table('order_transactions')->count();

        $this->actingAs($customer->fresh(), 'customer')
            ->withSession($this->checkoutSession(customer: $customer))
            ->post(route('checkout-complete-wallet'), ['payment_method' => OrderService::PAYMENT_METHOD_WALLET])
            ->assertRedirect();

        $this->assertCount(0, $this->placedOrders(customer: $customer));
        $this->assertSame($orderTransactionsBefore, DB::table('order_transactions')->count());
        $this->assertSame($cartRowsBefore, Cart::query()->where('customer_id', $customer->id)->count());
        $this->assertSame($shortBalance, round((float) $customer->fresh()->wallet_balance, 2));
        $this->assertSame($journalsBefore, DB::table('ledger_journals')->count());
        $this->assertContains('warning', collect(session(ToastMagic::SESSION_KEY, []))->pluck('type')->all());
    }

    public function test_v6_wallet_placement_refused_inside_the_listener_answers_the_insufficient_balance_code(): void
    {
        $customer = $this->customerWithRetailCart();
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);
        $customer->forceFill(['wallet_balance' => round($payableAmount - self::ONE_CENT, 2)])->save();
        $this->bypassWalletSufficiencyChecks();
        $address = $this->checkoutSession(customer: $customer);

        $this->withHeaders($this->actingAsCustomer($customer->fresh()))
            ->postJson('/api/v6/customer/orders/wallet', ['address_id' => $address['address_id'], 'billing_address_id' => $address['billing_address_id']])
            ->assertStatus(403)
            ->assertJsonPath('identical_code', 'order_wallet_insufficient_balance_403');

        $this->assertCount(0, $this->placedOrders(customer: $customer));
    }

    public function test_the_debit_is_the_total_of_the_cart_actually_placed_after_it_changed_since_the_early_check(): void
    {
        $customer = $this->customerWithRetailCart();
        $earlyAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);
        Cart::query()->where('customer_id', $customer->id)->increment('quantity');
        $customer->forceFill(['wallet_balance' => $earlyAmount * 10])->save();
        $session = $this->checkoutSession(customer: $customer);

        event(new CheckoutOrdersPlacingEvent(
            customer: $customer->fresh(),
            requestGuestId: null,
            orderCustomer: ['id' => $customer->id, 'is_guest' => 0],
            orderData: [
                'order_status' => OrderService::STATUS_CONFIRMED,
                'payment_method' => OrderService::PAYMENT_METHOD_WALLET,
                'payment_status' => OrderService::PAYMENT_STATUS_PAID,
                'transaction_ref' => '',
                'coupon_code' => null,
                'address_id' => $session['address_id'],
                'billing_address_id' => $session['billing_address_id'],
            ],
            checkoutSession: ['guest_id' => null, 'coupon_code' => null, 'address_id' => $session['address_id'], 'billing_address_id' => $session['billing_address_id'], 'order_note' => null],
            isWalletPayment: true,
        ));

        $placedTotal = (float) $this->placedOrders(customer: $customer)->sum('order_amount');
        $debit = (float) WalletTransaction::query()->where(['user_id' => $customer->id, 'transaction_type' => 'order_place'])->latest('id')->value('debit');

        $this->assertGreaterThan($earlyAmount, $placedTotal);
        $this->assertSame(round($placedTotal, 6), round($debit, 6));
        $this->assertSame(round($earlyAmount * 10 - $placedTotal, 6), round((float) $customer->fresh()->wallet_balance, 6));
    }

    public function test_in_multi_currency_a_total_that_does_not_survive_the_currency_round_trip_is_debited_exactly(): void
    {
        $customer = $this->customerWithRetailCart();
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);
        $rate = $this->rateThatRoundsAway(amount: $payableAmount);
        $this->pinMultiCurrency(defaultCurrencyRate: $rate);
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);

        $this->assertNotSame(round($payableAmount, 6), round((float) Convert::usd(Convert::default($payableAmount)), 6));

        $customer->forceFill(['wallet_balance' => $payableAmount])->save();

        $this->actingAs($customer->fresh(), 'customer')
            ->withSession($this->checkoutSession(customer: $customer))
            ->post(route('checkout-complete-wallet'), ['payment_method' => OrderService::PAYMENT_METHOD_WALLET])
            ->assertRedirect();

        $debit = (float) WalletTransaction::query()->where(['user_id' => $customer->id, 'transaction_type' => 'order_place'])->latest('id')->value('debit');

        $this->assertNotEmpty($this->placedOrders(customer: $customer));
        $this->assertSame(round($payableAmount, 6), round($debit, 6));
        $this->assertSame(0.0, round((float) $customer->fresh()->wallet_balance, 6));
    }

    public function test_both_checkout_payment_views_enable_the_wallet_submit_from_the_server_flag(): void
    {
        foreach ([
            'resources/themes/default/web-views/checkout/payment.blade.php',
            'resources/themes/theme_aster/theme-views/checkout/payment.blade.php',
        ] as $path) {
            $source = file_get_contents(base_path($path));

            $this->assertStringContainsString("{{ \$isWalletBalanceSufficient ? '' : 'disabled' }}", $source, $path);
            $this->assertStringContainsString('@if (! $isWalletBalanceSufficient)', $source, $path);
            $this->assertStringNotContainsString('$remain_balance > 0', $source, $path);
        }
    }

    public function test_a_short_wallet_shows_the_positive_shortfall_instead_of_a_negative_remaining_balance(): void
    {
        $customer = $this->customerWithRetailCart();
        $payableAmount = $this->payableAmountFor(customer: $customer, walletBalance: 0);
        $shortBalance = round($payableAmount / 2, 2);

        $customer->forceFill(['wallet_balance' => $shortBalance])->save();

        $page = $this->paymentPage(customer: $customer);
        $shortfall = round($payableAmount - $shortBalance, 2);

        $this->assertSame($shortfall, round((float) $page->viewData('walletShortfall'), 2));
        $page->assertSee(webCurrencyConverter(amount: $shortfall), false);
        $page->assertDontSee(webCurrencyConverter(amount: $shortBalance - $payableAmount), false);
        $page->assertSee(translate('Insufficient balance'), false);
    }

    public function test_the_aster_wallet_modal_marks_the_shortfall_with_its_own_danger_colour(): void
    {
        $asterPayment = file_get_contents(base_path('resources/themes/theme_aster/theme-views/checkout/payment.blade.php'));

        $this->assertStringNotContainsString('__color-crimson', $asterPayment);
        $this->assertStringContainsString('class="text-danger mt-2">{{ translate(\'You do not have sufficient balance to pay for this order\') }}', $asterPayment);
    }

    private function bypassWalletSufficiencyChecks(): void
    {
        $customerService = Mockery::mock(app(CustomerService::class));
        $customerService->shouldReceive('isWalletBalanceSufficient')->andReturnTrue();
        $this->app->instance(CustomerService::class, $customerService);
    }

    private function rateThatRoundsAway(float $amount): float
    {
        for ($rate = 3.0; $rate < 4.0; $rate = round($rate + 0.001, 3)) {
            if (round($amount, 6) !== round(round($amount * $rate, 2) / $rate, 6)) {
                return $rate;
            }
        }

        $this->markTestSkipped('No exchange rate between 3 and 4 changes this payable amount in the currency round trip.');
    }

    private function pinMultiCurrency(float $defaultCurrencyRate): void
    {
        DB::table('currencies')->updateOrInsert(['code' => 'USD'], ['name' => 'USD', 'symbol' => '$', 'exchange_rate' => 1, 'status' => 1]);
        $currencyId = DB::table('currencies')->insertGetId(['name' => 'Wallet test', 'symbol' => 'WT', 'code' => 'WTC', 'exchange_rate' => $defaultCurrencyRate, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->pinBusinessSettings(settings: ['currency_model' => 'multi_currency', 'system_default_currency' => $currencyId]);
        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    private function payableAmountFor(User $customer, float $walletBalance): float
    {
        $customer->forceFill(['wallet_balance' => $walletBalance])->save();

        return (float) $this->paymentPage(customer: $customer)->viewData('amount');
    }

    private function paymentPage(User $customer)
    {
        return $this->actingAs($customer->fresh(), 'customer')
            ->withSession($this->checkoutSession(customer: $customer))
            ->get(route('checkout-payment'))
            ->assertOk();
    }

    private function placedOrders(User $customer)
    {
        return Order::query()
            ->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL])
            ->where('created_at', '>=', now()->subMinutes(5))
            ->get();
    }

    private function customerWithRetailCart(): User
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
        Cart::query()->where('customer_id', $customer->id)->delete();

        if (blank($customer->phone)) {
            $customer->forceFill(['phone' => '01700000000'])->save();
        }

        $product = $this->retailProduct();

        $this->actingAs($customer, 'customer')
            ->postJson(route('cart.add'), ['id' => $product->id, 'quantity' => max((int) $product->minimum_order_qty, (int) ceil(self::ORDER_SUBTOTAL / (float) $product->unit_price))])
            ->assertOk();

        $cartGroupId = Cart::query()->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::RETAIL])->value('cart_group_id');

        if ($cartGroupId === null) {
            $this->markTestSkipped('The retail product could not be added to the cart on this fixture.');
        }

        $this->selectShippingMethod(customer: $customer, product: $product, cartGroupId: (string) $cartGroupId);

        return $customer;
    }

    private function selectShippingMethod(User $customer, Model $product, string $cartGroupId): void
    {
        $isOrderWise = ShippingType::query()
            ->where(['seller_id' => (int) $product->user_id, 'context' => BusinessModule::RETAIL])
            ->value('shipping_type') === 'order_wise';

        if (! $isOrderWise) {
            return;
        }

        $method = $this->requireFixture(
            ShippingMethod::query()->where(['creator_id' => (int) $product->user_id, 'creator_type' => 'seller', 'status' => 1, 'context' => BusinessModule::RETAIL])->first(),
            'active order-wise shipping method',
        );

        $this->actingAs($customer, 'customer')
            ->getJson(route('customer.set-shipping-method', ['cart_group_id' => $cartGroupId, 'id' => $method->id]))
            ->assertOk();
    }

    private function checkoutSession(User $customer): array
    {
        $address = ShippingAddress::query()->firstOrCreate(
            ['customer_id' => $customer->id, 'is_guest' => 0, 'contact_person_name' => 'Wallet sufficiency fixture'],
            [
                'address_type' => 'home',
                'address' => 'Wallet road 1',
                'city' => 'Dhaka',
                'zip' => '1200',
                'country' => 'Bangladesh',
                'phone' => '01700000000',
                'latitude' => '23.8',
                'longitude' => '90.4',
                'is_billing' => 0,
            ],
        );

        return ['address_id' => $address->id, 'billing_address_id' => $address->id];
    }

    private function retailProduct(): Model
    {
        return $this->requireFixture(
            Product::query()
                ->where('business_module', BusinessModule::RETAIL)
                ->active()
                ->where('product_type', CartService::PRODUCT_TYPE_PHYSICAL)
                ->where(fn (Builder $query) => $query->whereNull('colors')->orWhere('colors', '[]'))
                ->where(fn (Builder $query) => $query->whereNull('choice_options')->orWhere('choice_options', '[]'))
                ->whereColumn('current_stock', '>=', 'minimum_order_qty')
                ->where('minimum_order_qty', '>', 0)
                ->where('unit_price', '>', 0)
                ->whereRaw('current_stock * unit_price >= ?', [self::ORDER_SUBTOTAL * 2])
                ->orderBy('id')
                ->first(),
            'active retail physical product without variations',
        );
    }

    private function bootStorefrontViewData(): void
    {
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function bootActiveTheme(): void
    {
        $themePath = base_path('resources/themes/'.config('app.theme'));

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
    }
}
