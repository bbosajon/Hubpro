<div class="col-lg-4">
    <div class="card text-dark sticky-top-80">
        <div class="card-body px-sm-4 d-flex flex-column gap-3">
            @php($systemTaxConfig = getTaxModuleSystemTypesConfig())
            @php($cartAllCount = $cartSummary['items']->count())
            @php($checkedCount = $cartSummary['checked_items']->count())
            @if ($cartAllCount > 0 && $checkedCount == 0)
                <span>{{ translate('Please check items before proceeding to checkout') }}</span>
            @elseif($cartAllCount == 0)
                <span>{{ translate('Empty cart') }}</span>
            @endif

            <h4 class="text-capitalize mb-0">{{ translate('Order summary') }}</h4>
            @if (auth('customer')->check() && $cartSummary['rejected_coupon_code'] !== null)
                <div class="alert alert-warning fs-14 mb-0 py-2 px-3">
                    {{ translate('Coupon :code is no longer valid', ['code' => $cartSummary['rejected_coupon_code']]) }}
                </div>
            @endif
            @if (auth('customer')->check() && $cartSummary['coupon_code'] === null)
                <form class="needs-validation" action="{{ route('coupon.apply') }}" method="post"
                      id="submit-coupon-code">
                    @csrf
                    <div class="form-group mb-0">
                        <div class="form-control focus-border pe-1 rounded d-flex align-items-center">
                            <input type="text" name="code" id="promo-code"
                                   class="w-100 text-dark bg-transparent border-0 focus-input"
                                   placeholder="{{ translate('Write coupon code here') }}" required>
                            <button class="btn btn-primary text-nowrap"
                                    id="coupon-code-apply" disabled>{{ translate('Apply') }}</button>
                        </div>
                    </div>
                </form>
            @endif
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                <div class="opacity-75 text-capitalize">{{ translate('Item Price') }}</div>
                <div class="fw-semibold">{{ webCurrencyConverter($cartSummary['subtotal']) }}</div>
            </div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                <div class="opacity-75 text-capitalize">{{ translate('Product Discount') }}</div>
                <div class="fw-semibold">{{ webCurrencyConverter($cartSummary['discount_on_product']) }}</div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                <div class="opacity-75 text-capitalize">{{ translate('Subtotal') }}</div>
                <div class="fw-semibold">{{ webCurrencyConverter($cartSummary['subtotal'] - $cartSummary['discount_on_product']) }}</div>
            </div>
            @if (auth('customer')->check() && $cartSummary['coupon_code'] !== null)
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                    <div class="opacity-75 text-capitalize">{{ translate('Coupon Discount') }}</div>
                    <div class="fw-semibold">
                        {{ '-' . webCurrencyConverter($cartSummary['coupon_discount']) }}
                    </div>
                </div>
                <div class="form-control focus-border rounded d-flex align-items-center justify-content-between gap-2 py-2">
                    <div class="d-flex align-items-center gap-2 text-primary fw-semibold text-break">
                        <i class="bi bi-ticket-perforated fs-16"></i>
                        <span>{{ $cartSummary['coupon_code'] }}</span>
                    </div>
                    <form action="{{ route('coupon.remove') }}" method="post" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">{{ translate('Remove') }}</button>
                    </form>
                </div>
            @endif

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                <div class="opacity-75 text-capitalize">{{ translate('Shipping') }}</div>
                <div class="fw-semibold">{{ webCurrencyConverter($cartSummary['shipping_cost_payable']) }}</div>
            </div>

            @if ($cartSummary['referral_discount'] > 0)
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                    <div class="opacity-75 text-capitalize">{{ translate('Referral Discount') }}</div>
                    <div class="fw-semibold">{{ '-' . webCurrencyConverter($cartSummary['referral_discount']) }}</div>
                </div>
            @endif

            @if($systemTaxConfig['SystemTaxVat']['is_active'] && !$systemTaxConfig['is_included'])
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                    <div class="opacity-75 text-capitalize">{{ translate('Tax') }}</div>
                    <div class="fw-semibold">{{ webCurrencyConverter(amount: $cartSummary['tax']) }}</div>
                </div>
            @endif

            <hr class="m-0" />

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 fs-16">
                <h5>
                    {{ translate('Total') }}
                    @if($systemTaxConfig['SystemTaxVat']['is_active'] && $systemTaxConfig['is_included'])
                        <span class="fs-12 fw-semibold">({{ translate('Tax : Inc.') }})</span>
                    @endif
                </h5>
                <h4 class="text-primary">{{ webCurrencyConverter($cartSummary['grand_total']) }}</h4>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                @if (str_contains(request()->url(), 'checkout-payment'))
                    <label class="custom-control custom-checkbox mb-3 d-flex user-select-none cursor-pointer">
                        <input type="checkbox" class="custom-control-input payment-input-checkbox">
                        <span class="custom-control-label">
                    <span>{{ translate('I agree to Your') }}</span>
                    <a class="font-size-sm text--primary fw-bold d-inline" target="_blank"
                       href="{{ route('business-page.view', ['slug' => 'terms-and-conditions']) }}">
                        {{ translate('Terms and condition') }}
                    </a>
                    @foreach($web_config['business_pages']->where('default_status', 1) as $businessPage)
                                @if($businessPage['slug'] == 'privacy-policy' || $businessPage['slug'] == 'refund-policy')
                                    <a class="font-size-sm text--primary fw-bold d-inline" target="_blank"
                                       href="{{ route('business-page.view', ['slug' => $businessPage['slug']]) }}">
                            , {{ translate(str_replace('-', '_', $businessPage['slug'])) }}
                            </a>
                                @endif
                            @endforeach
                    </span>
                    </label>
                @endif

                <a href="{{ route('home') }}" class="btn-link text-primary text-capitalize user-select-none fw-semibold">
                    <i class="fi fi-rr-angle-double-left fs-10"></i> {{ translate('Continue shopping') }}
                </a>

                @if (str_contains(request()->url(), 'checkout-payment'))
                    <button class="btn btn-primary text-capitalize custom-disabled" id="proceed-to-payment-action"
                            data-goto-checkout="{{ route('customer.choose-shipping-address-other') }}"
                            data-route="{{ route('checkout-payment') }}" data-type="{{ 'checkout-payment' }}"
                            {{ isset($isProductNullStatus) && $isProductNullStatus == 1 ? 'disabled' : '' }}
                            type="button">
                        {{ translate('Proceed to payment') }}
                    </button>
                @else
                    <button class="btn btn-primary text-capitalize {{ $checkedCount <= 0 ? 'custom-disabled' : '' }}"
                            id="proceed-to-next-action"
                            data-goto-checkout="{{ route('customer.choose-shipping-address-other') }}"
                            data-checkout-payment="{{ route('checkout-payment') }}"
                            {{ isset($isProductNullStatus) && $isProductNullStatus == 1 ? 'disabled' : '' }}
                            type="button">
                        {{ translate('Proceed to next') }}
                    </button>
                @endif
            </div>
        </div>
    </div>
</div>
