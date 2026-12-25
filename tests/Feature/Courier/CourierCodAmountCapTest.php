<?php

namespace Tests\Feature\Courier;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Services\Courier\HostCourierCodAmountResolver;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Modules\Courier\app\Contracts\CourierCodAmountResolver;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Requests\RecipientData;
use Modules\Courier\app\Exceptions\CourierException;
use Modules\Courier\app\Http\Requests\Admin\SendToCourierRequest;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class CourierCodAmountCapTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use PinsCurrencies;

    private const PATHAO = 'pathao';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! interface_exists(CourierCodAmountResolver::class) || ! app(CourierCodAmountResolver::class) instanceof HostCourierCodAmountResolver) {
            $this->markTestSkipped('The Courier addon is not published.');
        }

        $this->withSession(['local' => 'en']);
        app()->setLocale('en');
    }

    public function test_the_prefilled_cash_to_collect_of_an_order_with_extra_decimals_passes_its_own_cap(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD', decimals: 2);
        $order = $this->unpaidOrder(orderAmount: '119.204900000000');

        $prefilledCod = $this->prefilledCod(order: $order, provider: null);

        $this->assertSame(119.2, app(OrderService::class)->getCourierCodAmount(order: $order));
        $this->assertSame(119.2, $prefilledCod);
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: (string) $prefilledCod));
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: '119.20'));
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: '119'));
        $this->assertFalse($this->codAmountPasses(order: $order, codAmount: '119.21'));
    }

    public function test_the_cap_follows_the_configured_currency_decimal_places(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD', decimals: 3);
        $order = $this->unpaidOrder(orderAmount: '814.752000000000');

        $prefilledCod = $this->prefilledCod(order: $order, provider: null);

        $this->assertSame(814.752, $prefilledCod);
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: (string) $prefilledCod));
        $this->assertFalse($this->codAmountPasses(order: $order, codAmount: '814.753'));
    }

    public function test_without_a_partner_currency_the_cash_to_collect_is_in_the_store_default_currency(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC', decimals: 2);
        $order = $this->unpaidOrder(orderAmount: '10.000000000000');

        $this->assertSame(usdToDefaultCurrency(amount: 10), $this->prefilledCod(order: $order, provider: null));
        $this->assertSame(3.08, $this->prefilledCod(order: $order, provider: null));
    }

    public function test_pathao_cash_to_collect_is_whole_taka_on_a_store_whose_default_currency_is_not_bdt(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD', decimals: 2);
        $order = $this->unpaidOrder(orderAmount: '119.204900000000');

        $prefilledCod = $this->prefilledCod(order: $order, provider: self::PATHAO);

        $this->assertSame(10013.0, $prefilledCod);
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: '10013', provider: self::PATHAO));
        $this->assertFalse($this->codAmountPasses(order: $order, codAmount: '10014', provider: self::PATHAO));
        $this->assertFalse($this->codAmountPasses(order: $order, codAmount: '10012.5', provider: self::PATHAO));
    }

    public function test_pathao_cash_to_collect_rounds_half_up_to_whole_taka(): void
    {
        $this->pinCurrencies(rates: ['USD' => 1, 'BDT' => 100], defaultCode: 'USD', decimals: 2);
        $order = $this->unpaidOrder(orderAmount: '12.345000000000');

        $this->assertSame(1235.0, $this->prefilledCod(order: $order, provider: self::PATHAO));
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: '1235', provider: self::PATHAO));
    }

    public function test_a_bdt_default_store_sends_the_order_amount_unchanged_in_taka(): void
    {
        $this->pinCurrencies(rates: ['BDT' => 1], defaultCode: 'BDT', currencyModel: 'single_currency', decimals: 2);
        $order = $this->unpaidOrder(orderAmount: '1450.400000000000');

        $this->assertSame(1450.0, $this->prefilledCod(order: $order, provider: self::PATHAO));
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: '1450', provider: self::PATHAO));
        $this->assertFalse($this->codAmountPasses(order: $order, codAmount: '1451', provider: self::PATHAO));
    }

    public function test_cash_cannot_be_collected_through_pathao_when_bdt_is_not_an_active_currency(): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', decimals: 2);
        DB::table('currencies')->where('code', 'BDT')->update(['status' => 0]);
        $this->forgetCurrencyState();
        $order = $this->unpaidOrder(orderAmount: '25.000000000000');

        $this->assertFalse(app(CourierCodAmountResolver::class)->canCollectIn(currency: 'BDT'));
        $this->assertNull($this->prefilledCod(order: $order, provider: self::PATHAO));
        $this->assertFalse($this->codAmountPasses(order: $order, codAmount: '2100', provider: self::PATHAO));
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: '0', provider: self::PATHAO));
        $this->assertStringContainsString('BDT', $this->codAmountErrors(order: $order, codAmount: '2100', provider: self::PATHAO)[0] ?? '');
    }

    public function test_a_single_currency_store_in_another_currency_cannot_collect_taka(): void
    {
        $this->pinCurrencies(rates: ['USD' => 1, 'BDT' => 84], defaultCode: 'USD', currencyModel: 'single_currency', decimals: 2);

        $this->assertFalse(app(CourierCodAmountResolver::class)->canCollectIn(currency: 'BDT'));
        $this->assertTrue(app(CourierCodAmountResolver::class)->canCollectIn(currency: 'USD'));
        $this->assertTrue(app(CourierCodAmountResolver::class)->canCollectIn(currency: null));
    }

    public function test_sending_cash_to_collect_through_pathao_without_bdt_is_refused_before_the_carrier_is_called(): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', decimals: 2);
        DB::table('currencies')->where('code', 'BDT')->update(['status' => 0]);
        $this->forgetCurrencyState();
        $this->enablePlatformPathao();
        Http::fake();

        try {
            app(CourierService::class)->ship(new OrderData(
                hostOrderReference: '999999001',
                recipient: new RecipientData(name: 'Customer', phone: '01712345678', address: 'House 1, Road 2, Dhaka', cityId: '1', zoneId: '2', areaId: '3'),
                codAmount: 2100.0,
                weight: 1.0,
            ), self::PATHAO);
            $this->fail('A cash collection in an unavailable currency was sent to the carrier.');
        } catch (CourierException $exception) {
            $this->assertSame('This delivery partner collects cash in a currency this store has not set up.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_wholesale_order_gets_the_same_cash_to_collect_and_cap_as_a_retail_order(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD', decimals: 2);
        $retailOrder = $this->unpaidOrder(orderAmount: '119.204900000000');
        $wholesaleOrder = $this->unpaidOrder(orderAmount: '119.204900000000', businessModule: BusinessModule::WHOLESALE);

        foreach ([null, self::PATHAO] as $provider) {
            $retailCod = $this->prefilledCod(order: $retailOrder, provider: $provider);

            $this->assertNotNull($retailCod);
            $this->assertSame($retailCod, $this->prefilledCod(order: $wholesaleOrder, provider: $provider));
        }

        $this->assertTrue($this->codAmountPasses(order: $wholesaleOrder, codAmount: '119.20'));
        $this->assertFalse($this->codAmountPasses(order: $wholesaleOrder, codAmount: '119.21'));
        $this->assertTrue($this->codAmountPasses(order: $wholesaleOrder, codAmount: '10013', provider: self::PATHAO));
        $this->assertFalse($this->codAmountPasses(order: $wholesaleOrder, codAmount: '10014', provider: self::PATHAO));
    }

    public function test_a_paid_wholesale_order_has_nothing_to_collect(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD', decimals: 2);
        $order = $this->unpaidOrder(orderAmount: '50.000000000000', businessModule: BusinessModule::WHOLESALE);
        $order->forceFill(['payment_status' => 'paid'])->save();

        $this->assertSame(0.0, $this->prefilledCod(order: $order->fresh(), provider: self::PATHAO));
        $this->assertFalse($this->codAmountPasses(order: $order->fresh(), codAmount: '1', provider: self::PATHAO));
    }

    public function test_the_send_to_courier_form_prefills_each_partner_in_its_own_collection_currency(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'USD', decimals: 2);
        $this->enablePlatformPathao();
        $order = $this->unpaidOrder(orderAmount: '119.204900000000');

        $html = view('courier::admin.send-to-courier', ['courierOrder' => [
            'id' => $order->id,
            'name' => 'Customer',
            'phone' => '01712345678',
            'address' => 'House 1, Road 2, Dhaka',
            'cod' => 119.2,
            'cod_locked' => false,
            'amount' => 119.2049,
        ]])->render();

        preg_match('/data-providers="([^"]*)"/', $html, $matches);
        $providers = collect(json_decode(html_entity_decode($matches[1] ?? '[]'), true))->keyBy('id');

        $this->assertSame('BDT', $providers[self::PATHAO]['currency'] ?? null);
        $this->assertSame(0, $providers[self::PATHAO]['cod_amount_decimals'] ?? null);
        $this->assertEquals(10013, $providers[self::PATHAO]['cod_amount'] ?? null);
        $this->assertTrue($providers[self::PATHAO]['can_collect_cash'] ?? false);
        $this->assertTrue($this->codAmountPasses(order: $order, codAmount: (string) $providers[self::PATHAO]['cod_amount'], provider: self::PATHAO));
    }

    private function unpaidOrder(string $orderAmount, string $businessModule = BusinessModule::RETAIL): Order
    {
        $order = Order::query()->businessModule($businessModule)->orderBy('id')->first();

        if ($order === null) {
            $this->markTestSkipped("The test database holds no {$businessModule} order.");
        }

        $order->forceFill(['order_amount' => $orderAmount, 'payment_status' => 'unpaid', 'edit_due_amount' => 0])->save();

        return $order->fresh();
    }

    private function prefilledCod(Order $order, ?string $provider): ?float
    {
        $driver = $provider === null ? null : app(ProviderRegistry::class)->driver($provider);

        return app(CourierCodAmountResolver::class)->resolveCodAmount(
            hostOrderReference: (string) $order->id,
            currency: $driver?->currency(),
            decimals: $driver?->codAmountDecimals(),
        );
    }

    private function codAmountPasses(Order $order, string $codAmount, ?string $provider = null): bool
    {
        return $this->codAmountErrors(order: $order, codAmount: $codAmount, provider: $provider) === [];
    }

    private function codAmountErrors(Order $order, string $codAmount, ?string $provider = null): array
    {
        $request = SendToCourierRequest::create('/admin/settings/courier/dispatch', 'POST', array_filter([
            'host_order_reference' => (string) $order->id,
            'provider' => $provider,
            'cod_amount' => $codAmount,
        ], static fn (?string $value): bool => $value !== null));
        $request->setContainer($this->app);

        return Validator::make(['cod_amount' => $codAmount], ['cod_amount' => $request->rules()['cod_amount']])->errors()->get('cod_amount');
    }

    private function enablePlatformPathao(): void
    {
        $owner = CourierOwner::platform(BusinessModule::RETAIL);

        CourierProviderSetting::query()->forOwner($owner)->where('provider', self::PATHAO)->delete();
        CourierProviderSetting::create([
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'business_module' => $owner->businessModule,
            'provider' => self::PATHAO,
            'credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'merchant@example.com', 'password' => 'secret', 'store_id' => '1'],
            'settings' => ['environment' => 'sandbox'],
            'is_active' => true,
        ]);
    }
}
