<?php

namespace Tests\Feature\Deliveryman;

use App\Models\DeliveryMan;
use App\Models\DeliverymanWallet;
use App\Models\WithdrawRequest;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class WithdrawCurrencyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;

    private const WITHDRAW_URI = 'api/v6/delivery-man/withdraws';

    private const DEFAULT_CURRENCY_RATE = 120;

    private const WITHDRAWABLE_USD = 100.0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        $this->pinCurrencies(rates: ['USD' => 1, 'BDT' => self::DEFAULT_CURRENCY_RATE], defaultCode: 'BDT');
    }

    public function test_a_withdraw_typed_in_the_default_currency_reserves_its_usd_value(): void
    {
        $deliveryMan = $this->deliveryManWithWallet();

        $this->postJson(self::WITHDRAW_URI, ['amount' => 1200], $this->deliveryManHeaders(deliveryMan: $deliveryMan))->assertCreated();

        $this->assertEqualsWithDelta(10, (float) WithdrawRequest::query()->where('delivery_man_id', $deliveryMan->id)->value('amount'), 0.0001);
        $this->assertEqualsWithDelta(10, (float) DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->value('pending_withdraw'), 0.0001);
    }

    public function test_the_whole_balance_typed_in_the_default_currency_is_accepted(): void
    {
        $deliveryMan = $this->deliveryManWithWallet();

        $this->postJson(self::WITHDRAW_URI, ['amount' => self::WITHDRAWABLE_USD * self::DEFAULT_CURRENCY_RATE], $this->deliveryManHeaders(deliveryMan: $deliveryMan))->assertCreated();

        $this->assertEqualsWithDelta(self::WITHDRAWABLE_USD, (float) DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->value('pending_withdraw'), 0.0001);
    }

    private function deliveryManWithWallet(): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Currency',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'withdraw-currency-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
            'auth_token' => Str::random(50),
        ])->save();

        DeliverymanWallet::query()->create([
            'delivery_man_id' => $deliveryMan->id,
            'cash_in_hand' => 0,
            'current_balance' => self::WITHDRAWABLE_USD,
            'pending_withdraw' => 0,
            'total_withdraw' => 0,
        ]);

        return $deliveryMan;
    }
}
