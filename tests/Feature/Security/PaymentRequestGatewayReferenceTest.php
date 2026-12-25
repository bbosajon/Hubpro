<?php

namespace Tests\Feature\Security;

use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PaymentRequestGatewayReferenceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_gateway_reference_is_written_once_and_never_overwritten(): void
    {
        $id = $this->createPaymentRequest();
        $service = app(PaymentRequestService::class);

        $this->assertTrue($service->recordGatewayReference(id: $id, reference: 'ref-first'));
        $this->assertFalse($service->recordGatewayReference(id: $id, reference: 'ref-attacker'));
        $this->assertFalse($service->recordGatewayReference(id: $id, reference: ''));
        $this->assertSame('ref-first', DB::table('payment_requests')->where('id', $id)->value('gateway_reference'));
    }

    public function test_payment_request_is_found_by_method_and_gateway_reference(): void
    {
        $id = $this->createPaymentRequest();
        $other = $this->createPaymentRequest(paymentMethod: 'paypal');
        $service = app(PaymentRequestService::class);
        $service->recordGatewayReference(id: $id, reference: 'ref-lookup');
        $service->recordGatewayReference(id: $other, reference: 'ref-other');

        $this->assertSame($id, $service->findByGatewayReference(paymentMethod: 'stripe', reference: 'ref-lookup')?->id);
        $this->assertNull($service->findByGatewayReference(paymentMethod: 'paypal', reference: 'ref-lookup'));
        $this->assertNull($service->findByGatewayReference(paymentMethod: 'stripe', reference: 'ref-unknown'));
    }

    public function test_empty_reference_never_matches_unrelated_rows(): void
    {
        $this->createPaymentRequest();
        $service = app(PaymentRequestService::class);

        $this->assertNull($service->findByGatewayReference(paymentMethod: 'stripe', reference: ''));
        $this->assertNull($service->findByGatewayReference(paymentMethod: '', reference: 'ref-any'));
    }

    public function test_same_reference_is_refused_for_a_second_request_of_the_same_method(): void
    {
        $first = $this->createPaymentRequest();
        $second = $this->createPaymentRequest();
        $third = $this->createPaymentRequest(paymentMethod: 'paypal');
        $service = app(PaymentRequestService::class);

        $this->assertTrue($service->recordGatewayReference(id: $first, reference: 'ref-shared'));
        $this->assertFalse($service->recordGatewayReference(id: $second, reference: 'ref-shared'));
        $this->assertTrue($service->recordGatewayReference(id: $third, reference: 'ref-shared'));
        $this->assertNull(DB::table('payment_requests')->where('id', $second)->value('gateway_reference'));
    }

    public function test_recording_the_same_reference_again_is_idempotent(): void
    {
        $id = $this->createPaymentRequest();
        $service = app(PaymentRequestService::class);

        $this->assertTrue($service->recordGatewayReference(id: $id, reference: 'ref-reload'));
        $this->assertTrue($service->recordGatewayReference(id: $id, reference: 'ref-reload'));
        $this->assertFalse($service->recordGatewayReference(id: $id, reference: 'ref-different'));
    }

    public function test_reference_longer_than_the_column_is_refused(): void
    {
        $id = $this->createPaymentRequest();
        $service = app(PaymentRequestService::class);

        $this->assertFalse($service->recordGatewayReference(id: $id, reference: str_repeat('a', 192)));
        $this->assertTrue($service->recordGatewayReference(id: $id, reference: str_repeat('a', 191)));
    }

    public function test_decimal_strings_convert_with_exact_half_up_rounding(): void
    {
        $service = app(PaymentRequestService::class);

        $this->assertSame(2000, $service->getMinorUnitsFromAmount(amount: '19.995', currency: 'USD'));
        $this->assertSame(1999, $service->getMinorUnitsFromAmount(amount: '19.994', currency: 'USD'));
        $this->assertSame(1500, $service->getMinorUnitsFromAmount(amount: '1500.4', currency: 'JPY'));
        $this->assertSame(1501, $service->getMinorUnitsFromAmount(amount: '1500.5', currency: 'JPY'));
        $this->assertSame(2345, $service->getMinorUnitsFromAmount(amount: '2.345', currency: 'KWD'));
        $this->assertSame(10000, $service->getMinorUnitsFromAmount(amount: '100.00000000000000000000', currency: 'USD'));
        $this->assertSame(1000, $service->getMinorUnitsFromAmount(amount: 10, currency: 'USD'));
        $this->assertSame(115, $service->getMinorUnitsFromAmount(amount: 1.15, currency: 'USD'));
        $this->assertSame(100, $service->getMinorUnitsFromAmount(amount: '1', currency: 'HUF', exponent: 2));
    }

    public function test_float_amounts_use_the_shortest_round_trip_representation(): void
    {
        $service = app(PaymentRequestService::class);

        $this->assertSame(123456701, $service->getMinorUnitsFromAmount(amount: 1234567.005, currency: 'USD'));
        $this->assertSame(2000, $service->getMinorUnitsFromAmount(amount: 19.995, currency: 'USD'));
        $this->assertSame(1, $service->getMinorUnitsFromAmount(amount: 1.0E-5, currency: 'USD', exponent: 5));
        $this->assertSame(0, $service->getMinorUnitsFromAmount(amount: 1.0E-5, currency: 'USD'));
        $this->assertSame(10000000000000000, $service->getMinorUnitsFromAmount(amount: 1.0E+14, currency: 'USD'));
    }

    public function test_amounts_with_more_than_fifteen_integer_digits_or_invalid_shape_are_refused(): void
    {
        $service = app(PaymentRequestService::class);

        $this->assertSame(99999999999999900, $service->getMinorUnitsFromAmount(amount: '999999999999999', currency: 'USD'));

        foreach (['1000000000000000', '1000000000000000.50', -5, '-1.00', 'abc', '', '1e5', '1,5', NAN, INF, 1.0E+16] as $invalid) {
            try {
                $service->getMinorUnitsFromAmount(amount: $invalid, currency: 'USD');
                $this->fail('Expected InvalidArgumentException for '.var_export($invalid, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_stored_decimal_40_20_amount_converts_exactly(): void
    {
        $service = app(PaymentRequestService::class);
        $paymentRequest = PaymentRequest::query()->find($this->createPaymentRequest(amount: '100.00000000000000000000'));

        $this->assertSame(10000, $service->getAmountInMinorUnits(paymentRequest: $paymentRequest));
    }

    public function test_fixed_currency_gateways_match_only_when_the_request_is_in_that_currency(): void
    {
        $service = app(PaymentRequestService::class);
        $bdt = PaymentRequest::query()->find($this->createPaymentRequest(amount: '500', currency: 'BDT'));
        $usd = PaymentRequest::query()->find($this->createPaymentRequest(amount: '500', currency: 'USD'));

        $this->assertTrue($service->isAmountMatched(paymentRequest: $bdt, amountMinorUnits: 50000, currency: 'BDT', expectedCurrency: 'bdt'));
        $this->assertFalse($service->isAmountMatched(paymentRequest: $bdt, amountMinorUnits: 50000, currency: 'USD', expectedCurrency: 'BDT'));
        $this->assertFalse($service->isAmountMatched(paymentRequest: $usd, amountMinorUnits: 50000, currency: 'BDT', expectedCurrency: 'BDT'));
    }

    public function test_amount_check_rejects_lower_higher_and_different_currency(): void
    {
        $paymentRequest = PaymentRequest::query()->find($this->createPaymentRequest(amount: '19.99'));
        $service = app(PaymentRequestService::class);

        $this->assertTrue($service->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: 1999, currency: 'usd'));
        $this->assertFalse($service->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: 1998, currency: 'USD'));
        $this->assertFalse($service->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: 2000, currency: 'USD'));
        $this->assertFalse($service->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: 1999, currency: 'EUR'));
    }

    public function test_minor_units_survive_float_drift(): void
    {
        $service = app(PaymentRequestService::class);
        $paymentRequest = PaymentRequest::query()->find($this->createPaymentRequest(amount: '1.15'));

        $this->assertSame(115, $service->getAmountInMinorUnits(paymentRequest: $paymentRequest));
        $paymentRequest = PaymentRequest::query()->find($this->createPaymentRequest(amount: '0.29'));
        $this->assertSame(29, $service->getAmountInMinorUnits(paymentRequest: $paymentRequest));
    }

    public function test_zero_and_three_decimal_currencies_use_their_own_exponent(): void
    {
        $service = app(PaymentRequestService::class);
        $yen = PaymentRequest::query()->find($this->createPaymentRequest(amount: '1500', currency: 'JPY'));
        $dinar = PaymentRequest::query()->find($this->createPaymentRequest(amount: '2.345', currency: 'KWD'));

        $this->assertSame(1500, $service->getAmountInMinorUnits(paymentRequest: $yen));
        $this->assertTrue($service->isAmountMatched(paymentRequest: $yen, amountMinorUnits: 1500, currency: 'jpy'));
        $this->assertFalse($service->isAmountMatched(paymentRequest: $yen, amountMinorUnits: 150000, currency: 'JPY'));
        $this->assertSame(2345, $service->getAmountInMinorUnits(paymentRequest: $dinar));
    }

    private function createPaymentRequest(string $amount = '100', string $currency = 'USD', string $paymentMethod = 'stripe'): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '1',
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => 'add_fund_to_wallet_success',
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => $currency,
            'payment_method' => $paymentMethod,
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
