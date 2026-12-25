<?php

namespace Tests\Feature\Checkout;

use App\Http\Requests\Customer\Order\DigitalPaymentRequest;
use App\Http\Requests\Customer\OrderPlacement\CashOnDeliveryRequest;
use App\Http\Requests\Customer\OrderPlacement\OfflinePaymentRequest;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckoutAccountPasswordTest extends TestCase
{
    public static function passwordCases(): array
    {
        $cases = [];

        foreach ([CashOnDeliveryRequest::class, OfflinePaymentRequest::class, DigitalPaymentRequest::class] as $requestClass) {
            $name = class_basename($requestClass);
            $cases[$name.' without an account'] = [$requestClass, ['password' => null], true];
            $cases[$name.' account without a password'] = [$requestClass, ['is_check_create_account' => 1, 'password' => null], false];
            $cases[$name.' account with a short password'] = [$requestClass, ['is_check_create_account' => 1, 'password' => 'a1b2c3'], false];
            $cases[$name.' account with a valid password'] = [$requestClass, ['is_check_create_account' => 1, 'password' => 'a1b2c3d4'], true];
        }

        return $cases;
    }

    #[DataProvider('passwordCases')]
    public function test_a_checkout_account_needs_a_password_of_eight_characters(string $requestClass, array $input, bool $isValid): void
    {
        $request = $requestClass::create(uri: '/api/v6/customer/orders/cash-on-delivery', method: 'POST');
        $rules = array_intersect_key($request->rules(), ['password' => true]);

        $this->assertSame($isValid, Validator::make($input, $rules, $request->messages())->passes());
    }
}
