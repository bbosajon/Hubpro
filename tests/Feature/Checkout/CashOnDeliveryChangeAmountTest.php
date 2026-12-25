<?php

namespace Tests\Feature\Checkout;

use App\Http\Requests\Customer\Order\DuePaymentRequest;
use App\Http\Requests\Customer\OrderPlacement\CashOnDeliveryRequest;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CashOnDeliveryChangeAmountTest extends TestCase
{
    public static function changeAmounts(): array
    {
        return [
            'negative' => [-500, false],
            'zero' => [0, true],
            'positive' => [250.5, true],
            'empty' => [null, true],
        ];
    }

    #[DataProvider('changeAmounts')]
    public function test_the_change_amount_is_never_negative(int|float|null $amount, bool $isValid): void
    {
        $request = new CashOnDeliveryRequest;

        $validator = Validator::make(['bring_change_amount' => $amount], $request->rules(), $request->messages());

        $this->assertSame($isValid, $validator->passes());
    }

    #[DataProvider('changeAmounts')]
    public function test_the_due_payment_change_amount_is_never_negative(int|float|null $amount, bool $isValid): void
    {
        $request = new DuePaymentRequest;

        $validator = Validator::make(['bring_change_amount_input' => $amount], array_intersect_key($request->rules(), ['bring_change_amount_input' => true]), $request->messages());

        $this->assertSame($isValid, $validator->passes());
    }
}
