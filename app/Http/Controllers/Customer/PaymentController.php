<?php

namespace App\Http\Controllers\Customer;

use App\Events\CheckoutCartStateRequestedEvent;
use App\Http\Controllers\Controller;
use App\Library\Payer;
use App\Library\Payment as PaymentInfo;
use App\Library\Receiver;
use App\Services\New\CartService;
use App\Services\New\CurrencyService;
use App\Services\New\OrderPlacementService;
use App\Services\New\OrderService;
use App\Services\New\ShippingAddressService;
use App\Traits\Payment;
use App\Traits\PaymentGatewayTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    use Payment, PaymentGatewayTrait;

    private const PAYMENT_PLATFORM_WEB = 'web';

    private const MULTI_CURRENCY = 'multi_currency';

    private const RECEIVER_ID = '100';

    private const RECEIVER_NAME = 'receiver_name';

    private const RECEIVER_IMAGE = 'example.png';

    private const GUEST_PAYER_NAME = 'Contact person name';

    private const CHECKOUT_SUCCESS_HOOK = 'retail_payment_success';

    private const CHECKOUT_FAILURE_HOOK = 'retail_payment_fail';

    private const CHECKOUT_ATTRIBUTE = 'order';

    public function __construct(
        private readonly CartService $cartService,
        private readonly CurrencyService $currencyService,
        private readonly ShippingAddressService $shippingAddressService,
    ) {}

    public function getCustomerPaymentRequest(Request $request): mixed
    {
        $customer = auth('customer')->user();
        $guestId = $request['is_guest'] ? $request['guest_id'] : (session('guest_id') ?? 0);
        $cartOwnerId = $customer === null ? null : (int) $customer->id;

        $additionalData = $this->getCheckoutPaymentPayload(request: $request, customer: $customer, guestId: $guestId);

        $paymentAmount = $this->getQuotedPayableAmount(
            customer: $customer,
            guestId: $guestId,
            couponCode: $additionalData['coupon_code'],
            addressId: $additionalData['address_id'],
            billingAddressId: $additionalData['billing_address_id'],
        );

        $additionalData[OrderService::PAYMENT_PAYLOAD_ORDER_AMOUNT] = $paymentAmount;
        $additionalData[OrderService::PAYMENT_PAYLOAD_CART_GROUP_IDS] = $this->cartService->getCartGroupIds(
            customerId: $cartOwnerId,
            guestId: $cartOwnerId === null ? $guestId : 0,
            type: CartService::TYPE_CHECKED,
        );

        if ($customer === null) {
            $payer = $this->getGuestPayer(guestId: $guestId);
        } else {
            $payer = new Payer($customer['f_name'].' '.$customer['l_name'], $customer['email'], $customer['phone'], '');
            if (empty($customer['phone'])) {
                ToastMagic::error(translate('Please update your phone number'));

                return route('checkout-payment');
            }
        }

        if (getWebConfig(name: 'currency_model') == self::MULTI_CURRENCY) {
            $currencyCode = $this->currencyService->resolvePaymentGatewayCurrencyCode(
                supportedCurrencies: $this->getPaymentGatewaySupportedCurrencies(key: $request['payment_method']),
                currentCurrency: $this->getCurrentCurrencyCode(request: $request),
                gatewayKey: $request['payment_method'],
            );
            $paymentAmount = usdToAnotherCurrencyConverter(currencyCode: $currencyCode, amount: $paymentAmount);
        } else {
            $currencyCode = $this->currencyService->find(id: getWebConfig(name: 'system_default_currency'))?->code;
            if ($currencyCode === null) {
                ToastMagic::error(translate('Something went wrong'));

                return route('checkout-payment');
            }
        }

        return $this->generate_link(
            $payer,
            new PaymentInfo(
                success_hook: self::CHECKOUT_SUCCESS_HOOK,
                failure_hook: self::CHECKOUT_FAILURE_HOOK,
                currency_code: $currencyCode,
                payment_method: $request['payment_method'],
                payment_platform: $request['payment_platform'],
                payer_id: $customer === null ? $guestId : $customer['id'],
                receiver_id: self::RECEIVER_ID,
                additional_data: $additionalData,
                payment_amount: $paymentAmount,
                external_redirect_link: $request['payment_platform'] == self::PAYMENT_PLATFORM_WEB ? $request['external_redirect_link'] : null,
                attribute: self::CHECKOUT_ATTRIBUTE,
                attribute_id: idate('U'),
            ),
            new Receiver(self::RECEIVER_NAME, self::RECEIVER_IMAGE),
        );
    }

    /** @return array<string, mixed> */
    private function getCheckoutPaymentPayload(Request $request, ?Model $customer, mixed $guestId): array
    {
        $additionalData = [
            'business_name' => getWebConfig(name: 'company_name'),
            'business_logo' => getStorageImages(path: getWebConfig('company_web_logo'), type: 'shop'),
            'payment_mode' => $request->has('payment_platform') ? $request['payment_platform'] : self::PAYMENT_PLATFORM_WEB,
        ];

        $isGuestUser = $customer === null ? 1 : 0;
        $newCustomerId = null;
        $isGuestUserInOrder = $isGuestUser;

        if ($customer === null && session('newCustomerRegister')) {
            $additionalData['new_customer_info'] = session('newCustomerRegister');
            $newCustomerId = $guestId;
            $isGuestUserInOrder = 0;
        } elseif ($customer !== null) {
            $newCustomerId = 0;
            $isGuestUserInOrder = 0;
        }

        $additionalData['is_guest'] = $isGuestUser;
        $additionalData['customer_id'] = $customer !== null ? $customer->id : ($newCustomerId ?? $guestId);
        $additionalData['order_note'] = session('order_note') ?? null;
        $additionalData['address_id'] = session('address_id') ?? 0;
        $additionalData['billing_address_id'] = session('billing_address_id') ?? 0;
        $additionalData['coupon_code'] = session('coupon_code') ?? null;
        $additionalData['coupon_discount'] = session('coupon_discount') ?? 0;
        $additionalData['payment_request_from'] = $request['payment_mode'] ?? self::PAYMENT_PLATFORM_WEB;
        $additionalData['new_customer_id'] = $newCustomerId;
        $additionalData['is_guest_in_order'] = $isGuestUserInOrder;
        $additionalData['guest_id'] = $guestId;

        return $additionalData;
    }

    private function getGuestPayer(mixed $guestId): Payer
    {
        $address = $this->shippingAddressService->getList(
            dataLimit: 1,
            filters: ['customer_id' => $guestId, 'is_guest' => 1],
            sortBy: ShippingAddressService::SORT_LATEST,
        )->first();

        if ($address === null) {
            return new Payer(self::GUEST_PAYER_NAME, '', '', '');
        }

        return new Payer($address->contact_person_name, $address->email, $address->phone, '');
    }

    private function getCurrentCurrencyCode(Request $request): ?string
    {
        $currentCurrency = $request['current_currency_code'] ?? session('currency_code');

        return $currentCurrency === null ? null : (string) $currentCurrency;
    }

    private function getQuotedPayableAmount(?Model $customer, mixed $guestId, mixed $couponCode, mixed $addressId, mixed $billingAddressId): float
    {
        $checkoutSession = [];
        foreach (OrderPlacementService::CHECKOUT_SESSION_KEYS as $sessionKey) {
            $checkoutSession[$sessionKey] = session($sessionKey);
        }

        $cartState = new CheckoutCartStateRequestedEvent(
            customer: $customer,
            requestGuestId: $customer === null ? $guestId : null,
            checkoutSession: $checkoutSession,
            couponCode: $couponCode,
            shippingAddressId: $addressId,
            billingAddressId: $billingAddressId,
        );
        event($cartState);

        return $this->cartService->getPayableAmount(vendorWiseCartList: $cartState->cartState['vendor_carts']);
    }
}
