<?php

namespace Tests\Feature\Wallet;

use App\Events\AddFundToWalletEvent;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\New\WalletFundService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class AddFundCurrencyTest extends ContractTestCase
{
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use PinsCurrencies;
    use SeedsMobileAuth;

    private const MINIMUM_USD = 10;

    private const MAXIMUM_USD = 60;

    private const SINGLE_CURRENCY_GATEWAY = 'bkash';

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Event::fake([AddFundToWalletEvent::class]);
        DB::table('add_fund_bonus_categories')->update(['is_active' => 0]);
        $this->pinBusinessSettings(settings: [
            'wallet_status' => 1,
            'add_funds_to_wallet' => 1,
            'minimum_add_fund_amount' => self::MINIMUM_USD,
            'maximum_add_fund_amount' => self::MAXIMUM_USD,
        ]);
    }

    public static function rangeCases(): array
    {
        return [
            'rates against a stronger default, inside the range' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 'LRC', 18, null],
            'rates against a stronger default, above the maximum' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 'LRC', 19, WalletFundService::REASON_AMOUNT_OUT_OF_RANGE],
            'rates against a stronger default, below the minimum' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 'LRC', 3, WalletFundService::REASON_AMOUNT_OUT_OF_RANGE],
            'rates against usd, inside the range' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 'BDT', 5040, null],
            'rates against usd, above the maximum' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 'BDT', 5100, WalletFundService::REASON_AMOUNT_OUT_OF_RANGE],
            'rates against usd, no currency reads the default' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', null, 840, null],
        ];
    }

    #[Test]
    #[DataProvider('rangeCases')]
    public function the_v6_range_check_reads_the_amount_in_the_sent_currency(array $rates, string $defaultCode, ?string $currencyCode, float $amount, ?string $expectedReason): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);

        $this->assertSame($expectedReason, app(WalletFundService::class)->getBlockingReason(amount: $amount, currentCurrencyCode: $currencyCode));
    }

    #[Test]
    #[DataProvider('topUpCases')]
    public function a_v6_top_up_charges_the_gateway_currency_and_credits_the_requested_usd(array $rates, string $defaultCode, string $currentCurrencyCode, float $amount, float $expectedUsd): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);
        $customerId = $this->actingAsApiCustomer(['wallet_balance' => 0]);

        $this->apiPost('customer/wallet/funds', [
            'amount' => $amount,
            'payment_method' => self::SINGLE_CURRENCY_GATEWAY,
            'payment_platform' => 'app',
            'current_currency_code' => $currentCurrencyCode,
        ])->assertOk();

        $this->assertCreditedOnce(customerId: $customerId, expectedUsd: $expectedUsd);
    }

    #[Test]
    #[DataProvider('topUpCases')]
    public function a_web_top_up_charges_the_gateway_currency_and_credits_the_requested_usd(array $rates, string $defaultCode, string $currentCurrencyCode, float $amount, float $expectedUsd): void
    {
        $this->pinCurrencies(rates: $rates, defaultCode: $defaultCode);
        $customer = $this->webCustomer();
        $this->useSessionCurrency(code: $currentCurrencyCode);

        $this->actingAs($customer, 'customer')->post(route('customer.add-fund-request'), [
            'amount' => $amount,
            'payment_method' => self::SINGLE_CURRENCY_GATEWAY,
            'payment_platform' => 'web',
        ])->assertRedirect();

        $this->assertCreditedOnce(customerId: (int) $customer->id, expectedUsd: $expectedUsd);
    }

    #[Test]
    public function a_web_top_up_above_the_maximum_in_the_session_currency_creates_no_payment(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $customer = $this->webCustomer();
        $this->useSessionCurrency(code: 'ALT');

        $this->actingAs($customer, 'customer')->post(route('customer.add-fund-request'), [
            'amount' => 37,
            'payment_method' => self::SINGLE_CURRENCY_GATEWAY,
            'payment_platform' => 'web',
        ])->assertRedirect();

        $this->assertSame(0, PaymentRequest::query()->where('payer_id', (string) $customer->id)->count());
    }

    #[Test]
    public function a_web_top_up_with_an_array_amount_or_currency_is_refused_without_a_payment(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_DEFAULT, defaultCode: 'LRC');
        $customer = $this->webCustomer();

        foreach ([['amount' => [30]], ['amount' => 30, 'current_currency_code' => ['ALT']]] as $input) {
            $this->actingAs($customer, 'customer')->post(route('customer.add-fund-request'), [
                ...$input,
                'payment_method' => self::SINGLE_CURRENCY_GATEWAY,
                'payment_platform' => 'web',
            ])->assertRedirect();
        }

        $this->assertSame(0, PaymentRequest::query()->where('payer_id', (string) $customer->id)->count());
    }

    #[Test]
    public function a_web_top_up_is_refused_while_the_wallet_is_off_even_with_add_fund_on(): void
    {
        $this->pinCurrencies(rates: self::RATES_QUOTED_AGAINST_USD, defaultCode: 'BDT');
        $this->pinBusinessSetting(type: 'wallet_status', value: 0);
        $customer = $this->webCustomer();

        $this->actingAs($customer, 'customer')->post(route('customer.add-fund-request'), [
            'amount' => 840,
            'payment_method' => self::SINGLE_CURRENCY_GATEWAY,
            'payment_platform' => 'web',
        ])->assertRedirect();

        $this->actingAs($customer, 'customer')->post(route('customer.add-fund-request'), [
            'amount' => 840,
            'payment_method' => self::SINGLE_CURRENCY_GATEWAY,
            'payment_platform' => 'app',
            'payment_request_from' => 'app',
        ])->assertForbidden();

        $this->assertSame(0, PaymentRequest::query()->where('payer_id', (string) $customer->id)->count());
        $this->assertFalse(app(WalletFundService::class)->isAddFundEnabled());
    }

    public static function topUpCases(): array
    {
        return [
            'rates against a stronger default, paid in another gateway currency' => [self::RATES_QUOTED_AGAINST_DEFAULT, 'LRC', 'ALT', 30, 48.75],
            'rates against a stronger default, paid in the default currency' => [[...self::RATES_QUOTED_AGAINST_DEFAULT, 'BDT' => 1], 'BDT', 'BDT', 12, 39],
            'rates against usd, paid in the default currency' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 'BDT', 4200, 50],
            'rates against usd, shown in another currency' => [self::RATES_QUOTED_AGAINST_USD, 'BDT', 'ALT', 90, 45],
        ];
    }

    private function assertCreditedOnce(int $customerId, float $expectedUsd): void
    {
        $paymentRequest = PaymentRequest::query()->where('payer_id', (string) $customerId)->sole();
        $this->assertSame('BDT', $paymentRequest->currency_code);
        $this->assertEqualsWithDelta($expectedUsd * exchangeRate('BDT') / exchangeRate(USD), (float) $paymentRequest->payment_amount, 0.005);

        $paymentRequest->forceFill(['is_paid' => 1, 'transaction_id' => 'currency-'.Str::lower(Str::random(12))])->save();
        add_fund_to_wallet_success($paymentRequest->fresh());

        $halfMinorUnitInUsd = 0.005 * exchangeRate(USD) / exchangeRate('BDT');
        $this->assertEqualsWithDelta($expectedUsd, (float) DB::table('users')->where('id', $customerId)->value('wallet_balance'), $halfMinorUnitInUsd);
    }

    private function webCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Add fund currency customer', 'f_name' => 'Add', 'l_name' => 'Fund',
            'email' => 'add-fund-currency-'.Str::lower(Str::random(10)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999), 'password' => bcrypt(Str::random(16)),
            'wallet_balance' => 0, 'loyalty_point' => 0, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
