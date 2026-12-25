<aside class="col-lg-4 pt-4 pt-lg-2 px-max-md-0 order-summery-aside">
    <div class="__cart-total __cart-total_sticky">
        <h2 class="os-title">{{ translate('Order Summary') }}</h2>
        <div class="cart_total p-0">
            @php($systemTaxConfig = getTaxModuleSystemTypesConfig())
            @php($cartItemCount = $cartSummary['checked_items']->count())
            @php($totalSavedAmount = $cartSummary['total_saved'])

            @if ($totalSavedAmount > 0)
                <h6 class="text-center text-primary mb-4 d-flex align-items-center justify-content-center gap-2">
                    <img loading="lazy" decoding="async" class="svg" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/offer-dynamic.svg') }}" alt="">
                    {{ translate('You have Saved') }}
                    <strong>{{ webCurrencyConverter(amount: $totalSavedAmount) }}!</strong>
                </h6>
            @endif

            @if (auth('customer')->check() && $cartSummary['rejected_coupon_code'] !== null)
                <div class="alert alert-warning fs-14 mb-3 py-2 px-3">
                    {{ translate('Coupon :code is no longer valid', ['code' => $cartSummary['rejected_coupon_code']]) }}
                </div>
            @endif

            @if (auth('customer')->check() && $cartSummary['coupon_code'] === null)
                <div class="mb-3">
                    <form class="needs-validation coupon-code-form" action="javascript:" method="post" novalidate
                          id="coupon-code-ajax">
                        <div class="d-flex align-items-center form-control h-auto rounded pe-1 py-1">
                            <input class="input_code border-0 px-2 text-dark bg-transparent outline-0 w-100 fs-14"
                                    type="text" name="code" placeholder="{{ translate('Write coupon code here') }}"
                                    required>
                            <button class="btn btn--primary rounded text-nowrap fs-14" type="button"
                                    id="apply-coupon-code" disabled>
                                {{ translate('Apply') }}
                            </button>
                        </div>
                        <div class="invalid-feedback">{{ translate('Please provide coupon code') }}</div>
                    </form>
                </div>
            @endif

            <div class="d-flex justify-content-between">
                <span class="cart_title">{{ translate('Subtotal') }}</span>
                <span class="cart_value">
                    {{ webCurrencyConverter(amount: $cartSummary['subtotal']) }}
                </span>
            </div>
            @if (auth('customer')->check())
                @if ($cartSummary['coupon_code'] !== null)
                    <div class="d-flex justify-content-between">
                        <span class="cart_title">{{ translate('Coupon Discount') }}</span>
                        <span class="cart_value">
                            - {{ webCurrencyConverter(amount: $cartSummary['coupon_discount']) }}
                        </span>
                    </div>

                    <div class="py-2">
                        <div class="d-flex align-items-center form-control rounded-pill pl-3 p-1 text-primary">
                            <img loading="lazy" decoding="async" width="24" height="24"
                                class="svg mt-1"
                                src="{{ theme_asset(path: 'public/assets/front-end/img/icons/coupon-dynamic.svg') }}"
                                alt="">
                            <div class="px-2 d-flex justify-content-between w-100">
                                <div>
                                    {{ $cartSummary['coupon_code'] }}
                                    <span class="text-primary small">(
                                        -{{ webCurrencyConverter(amount: $cartSummary['coupon_discount']) }}
                                        )</span>
                                </div>
                                <form method="POST" action="{{ route('coupon.remove') }}">
                                    @csrf
                                    <button type="submit" class="bg-transparent border-0 text-danger cursor-pointer px-2">x</button>
                                </form>
                            </div>
                        </div>
                    </div>
                @endif
            @endif

            <div class="d-flex justify-content-between">
                <span class="cart_title">{{ translate('Shipping') }}</span>
                <span class="cart_value">
                    {{ webCurrencyConverter(amount: $cartSummary['shipping_cost_payable']) }}
                </span>
            </div>
            <div class="d-flex justify-content-between">
                <span class="cart_title">{{ translate('Discount on product') }}</span>
                <span class="cart_value">
                    - {{ webCurrencyConverter(amount: $cartSummary['discount_on_product']) }}
                </span>
            </div>
            @if($systemTaxConfig['SystemTaxVat']['is_active'] && !$systemTaxConfig['is_included'])
                <div class="d-flex justify-content-between">
                    <span class="cart_title">{{ translate('Tax') }}</span>
                    <span class="cart_value">
                        {{ webCurrencyConverter(amount: $cartSummary['tax']) }}
                    </span>
                </div>
            @endif

            @if ($cartSummary['referral_discount'] > 0)
                <div class="d-flex justify-content-between">
                    <span class="cart_title">{{ translate('Referral Discount') }}</span>
                    <span class="cart_value">
                        - {{ webCurrencyConverter(amount: $cartSummary['referral_discount']) }}
                    </span>
                </div>
            @endif

            <hr class="my-3">
            <div class="d-flex justify-content-between">
                <span class="cart_title text-primary font-weight-bold">
                    {{ translate('Total') }}
                    @if($systemTaxConfig['SystemTaxVat']['is_active'] && $systemTaxConfig['is_included'])
                        <span class="fs-12 font-weight--600">({{ translate('Tax : Inc.') }})</span>
                    @endif
                </span>
                <span class="cart_value">
                    {{ webCurrencyConverter(amount: $cartSummary['grand_total']) }}
                </span>
            </div>
        </div>
        @php($company_reliability = getWebConfig(name: 'company_reliability'))
        @if ($company_reliability != null)
        <div class="light-box p--20 mt-20">
            <div class="">
                <h5 class="fs-14 fw-semibold text-dark mb-2">
                    {{ translate('Why shop with us ?') }}
                </h5>
                <div class="footer-sliders d-flex flex-wrap gap-2">
                    @foreach ($company_reliability as $key => $value)
                        @if ($value['status'] == 1 && !empty($value['title']))
                            <div class="bg-white py-2 px-2 rounded d-flex align-items-center gap-2">
                                <img loading="lazy" decoding="async" class="order-summery-footer-image" alt=""
                                     src="{{ getStorageImages(path: imagePathProcessing(imageData: $value['image'], path: 'company-reliability'), type: 'source', source: theme_asset(path: 'public/assets/front-end/img') . '/' . $value['item'] . '.png') }}">
                                <div class="deal-title">{{ translate($value['title']) }}</div>
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>
        </div>
        @endif

        @php($checkoutButtonLabel = Route::currentRouteName() === 'checkout-details' ? translate('Continue to payment') : translate('Proceed to Checkout'))

        <div class="pt-4">
            @if (str_contains(request()->url(), 'checkout-payment'))
                <label class="custom-control custom-checkbox mb-3 d-flex user-select-none cursor-pointer">
                    <input type="checkbox" class="custom-control-input payment-input-checkbox">
                    <span class="custom-control-label">
                <span>{{ translate('I agree to Your') }}</span>
                <a class="font-size-sm text-primary d-inline" target="_blank"
                   href="{{ route('business-page.view', ['slug' => 'terms-and-conditions']) }}">
                    {{ translate('Terms and condition') }}
                </a>
                @foreach($web_config['business_pages']->where('default_status', 1) as $businessPage)
                            @if($businessPage['slug'] == 'privacy-policy' || $businessPage['slug'] == 'refund-policy')
                                <a class="font-size-sm text-primary d-inline" target="_blank"
                                   href="{{ route('business-page.view', ['slug' => $businessPage['slug']]) }}">
                            , {{ translate(str_replace('-', '_', $businessPage['slug'])) }}
                        </a>
                            @endif
                        @endforeach
                </span>
                </label>
            @endif

            @unless (in_array(Route::currentRouteName(), ['checkout-details', 'checkout-payment'], true))
                @include('web-views.partials._checkout-blockers')
            @endunless

            <a class="btn btn--primary btn-block proceed_to_next_button {{ $cartItemCount <= 0 ? 'custom-disabled' : '' }} action-checkout-function">
                {{ $checkoutButtonLabel }}
            </a>
        </div>

        <div class="d-flex justify-content-center mt-3">
            <a href="{{ route('home') }}" class="d-flex align-items-center gap-2 text-primary font-weight-bold">
                <i class="tio-back-ui fs-12"></i> {{ translate('Continue Shopping') }}
            </a>
        </div>

    </div>
</aside>

<div class="bottom-sticky3 bg-white p-3 shadow-sm w-100 d-lg-none">
    <div class="d-flex justify-content-center align-items-center fs-14 mb-2">
        <div class="product-description-label fw-semibold text-capitalize">{{ translate('Total price') }} :</div>
        &nbsp; <strong class="text-base">
            {{ webCurrencyConverter(amount: $cartSummary['grand_total']) }}
        </strong>
    </div>

    @if (str_contains(request()->url(), 'checkout-payment'))
        <label class="custom-control custom-checkbox mb-3 d-flex user-select-none cursor-pointer">
            <input type="checkbox" class="custom-control-input payment-input-checkbox">
            <span class="custom-control-label">
                <span>{{ translate('I agree to Your') }}</span>
                <a class="font-size-sm text-primary d-inline" target="_blank"
                   href="{{ route('business-page.view', ['slug' => 'terms-and-conditions']) }}">
                    {{ translate('Terms and condition') }}
                </a>
                @foreach($web_config['business_pages']->where('default_status', 1) as $businessPage)
                    @if($businessPage['slug'] == 'privacy-policy' || $businessPage['slug'] == 'refund-policy')
                        <a class="font-size-sm text-primary d-inline" target="_blank"
                           href="{{ route('business-page.view', ['slug' => $businessPage['slug']]) }}">
                            , {{ translate(str_replace('-', '_', $businessPage['slug'])) }}
                        </a>
                    @endif
                @endforeach
                </span>
        </label>
    @endif

    @unless (in_array(Route::currentRouteName(), ['checkout-details', 'checkout-payment'], true))
        @include('web-views.partials._checkout-blockers')
    @endunless

    <a data-route="{{ Route::currentRouteName() }}"
       class="btn btn--primary btn-block proceed_to_next_button text-capitalize {{ $cartItemCount <= 0 ? 'custom-disabled' : '' }} action-checkout-function">
        {{ $checkoutButtonLabel }}
    </a>
</div>

@push('script')
    <script>
        "use strict";
        $(document).ready(function() {
            orderSummaryStickyFunction()
        });
    </script>
@endpush
